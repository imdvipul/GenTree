<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/fcm_helper.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";
require_once __DIR__ . "/../../helpers/celebration_helper.php";

/**
 * Automated Unified Life Events, Birthdays, Anniversaries & Document Reminders Dispatcher
 *
 * Checks per user preference & timezone (default: 7 days, 3 days, 1 day, and same-day):
 *  1. Family member birthdays (dynamically from family_members.birth_date)
 *  2. Couple wedding anniversaries (dynamically from relationships.marriage_date)
 *  3. Family functions & recurring life_events
 *  4. Expiring documents & unpaid bills
 */

try {
    ensureCelebrationsSchema($pdo);
    $now = date('Y-m-d H:i:s');
    $totalPushes = 0;

    $insertNotifStmt = $pdo->prepare("
        INSERT INTO notifications (user_id, title, message, type, reference_token, is_read, created_at)
        VALUES (?, ?, ?, ?, ?, 0, NOW())
    ");

    $checkTokenStmt = $pdo->prepare("
        SELECT id FROM notifications
        WHERE user_id = ? AND type = ? AND reference_token = ?
        LIMIT 1
    ");

    $checkDailyTokenStmt = $pdo->prepare("
        SELECT id FROM notifications
        WHERE user_id = ? AND type = ? AND reference_token = ? AND DATE(created_at) = CURDATE()
        LIMIT 1
    ");

    // Preload preferences cache per user_id
    $prefsCache = [];
    $getPrefs = function (int $userId) use (&$prefsCache, $pdo): array {
        if (!isset($prefsCache[$userId])) {
            $prefsCache[$userId] = getUserNotificationPreferences($pdo, $userId);
        }
        return $prefsCache[$userId];
    };

    // Preload family -> active users map
    $familyUsersMap = [];
    $fmRows = $pdo->query("
        SELECT fm.family_id, fm.user_id
        FROM family_memberships fm
        JOIN users u ON u.id = fm.user_id AND u.isdelete = 0
        WHERE fm.status = 'active'
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($fmRows as $r) {
        $familyUsersMap[(int)$r['family_id']][] = (int)$r['user_id'];
    }

    $allActiveUserIds = $pdo->query("SELECT id FROM users WHERE isdelete = 0")->fetchAll(PDO::FETCH_COLUMN);

    // ────────────────────────────────────────────────────────────────────────────
    // 1️⃣ DYNAMIC MEMBER BIRTHDAYS (7d, 3d, 1d, Same Day)
    // ────────────────────────────────────────────────────────────────────────────
    $memberRows = $pdo->query("
        SELECT fm.id, fm.first_name, fm.last_name, fm.birth_date, uml.family_id
        FROM family_members fm
        JOIN user_member_links uml ON uml.member_id = fm.id
        WHERE fm.iddelete = 0
          AND fm.birth_date IS NOT NULL
          AND fm.birth_date != '0000-00-00'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $birthdayMemberIds = [];
    $memberFamilies = [];
    $memberMeta = [];
    foreach ($memberRows as $m) {
        $mid = (int)$m['id'];
        $birthdayMemberIds[$mid] = true;
        $memberMeta[$mid] = $m;
        $memberFamilies[$mid][(int)$m['family_id']] = true;
    }

    foreach ($memberMeta as $memberId => $bm) {
        $fullName = trim($bm['first_name'] . ' ' . ($bm['last_name'] ?? ''));

        $candidateUsers = [];
        foreach (array_keys($memberFamilies[$memberId] ?? []) as $fid) {
            foreach ($familyUsersMap[$fid] ?? [] as $uid) {
                $candidateUsers[$uid] = $fid;
            }
        }

        foreach ($candidateUsers as $uId => $famId) {
            $prefs = $getPrefs((int)$uId);
            if (!$prefs['birthday_reminders']) {
                continue;
            }

            $tz = new DateTimeZone($prefs['timezone']);
            $occ = computeNextOccurrenceData((string)$bm['birth_date'], $tz);
            if (!$occ || !in_array($occ['days_left'], $prefs['reminder_days'], true)) {
                continue;
            }

            $daysLeft = $occ['days_left'];
            $occYmd = str_replace('-', '', $occ['next_occurrence']);
            $notifType = $daysLeft === 0 ? 'event_today' : 'event_reminder';
            $refToken = "bday_{$memberId}_{$occYmd}_{$daysLeft}d";

            $checkTokenStmt->execute([(int)$uId, $notifType, $refToken]);
            if ($checkTokenStmt->fetch()) {
                continue;
            }

            $formattedDate = date('d M', strtotime($occ['next_occurrence']));
            $ageStr = $occ['years'] > 0 ? " (turning {$occ['years']})" : "";

            if ($daysLeft === 0) {
                $notifTitle = "🎂 Today is {$bm['first_name']}'s Birthday!";
                $notifMsg = "Wish {$fullName} a wonderful birthday today{$ageStr}! 🎉 Tap to view profile.";
            } elseif ($daysLeft === 1) {
                $notifTitle = "🎂 Birthday Tomorrow: {$bm['first_name']}";
                $notifMsg = "{$fullName}'s birthday is tomorrow ({$formattedDate}){$ageStr}. Send your warm wishes!";
            } else {
                $notifTitle = "🎂 Birthday in {$daysLeft} Days: {$bm['first_name']}";
                $notifMsg = "{$fullName}'s birthday is on {$formattedDate}{$ageStr}. Tap to plan wishes!";
            }

            $insertNotifStmt->execute([(int)$uId, $notifTitle, $notifMsg, $notifType, $refToken]);
            sendFcmNotification([(int)$uId], $notifTitle, $notifMsg, [
                'type'            => $notifType,
                'reference_token' => $refToken,
                'member_id'       => (string)$memberId,
                'family_id'       => (string)$famId,
            ]);
            $totalPushes++;
        }
    }

    // ────────────────────────────────────────────────────────────────────────────
    // 2️⃣ DYNAMIC COUPLE WEDDING ANNIVERSARIES (7d, 3d, 1d, Same Day)
    // ────────────────────────────────────────────────────────────────────────────
    $annivRows = $pdo->query("
        SELECT
            r.family_id,
            r.person_id,
            r.related_person_id,
            r.marriage_date,
            p1.first_name AS p1_first, p1.last_name AS p1_last,
            p2.first_name AS p2_first, p2.last_name AS p2_last
        FROM relationships r
        JOIN family_members p1 ON p1.id = r.person_id AND p1.iddelete = 0
        JOIN family_members p2 ON p2.id = r.related_person_id AND p2.iddelete = 0
        WHERE r.relation_type = 'spouse'
          AND r.is_active = 1
          AND r.marriage_date IS NOT NULL
          AND r.marriage_date != '0000-00-00'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $seenCouples = [];
    foreach ($annivRows as $row) {
        $idA = min((int)$row['person_id'], (int)$row['related_person_id']);
        $idB = max((int)$row['person_id'], (int)$row['related_person_id']);
        $famId = (int)$row['family_id'];
        $coupleKey = "{$famId}_{$idA}_{$idB}";
        if (isset($seenCouples[$coupleKey])) {
            continue;
        }
        $seenCouples[$coupleKey] = true;

        $nameA = trim($row['p1_first'] . ' ' . ($row['p1_last'] ?? ''));
        $nameB = trim($row['p2_first'] . ' ' . ($row['p2_last'] ?? ''));
        $coupleLabel = "{$nameA} & {$nameB}";

        foreach ($familyUsersMap[$famId] ?? [] as $uId) {
            $prefs = $getPrefs((int)$uId);
            if (!$prefs['anniversary_reminders']) {
                continue;
            }

            $tz = new DateTimeZone($prefs['timezone']);
            $occ = computeNextOccurrenceData((string)$row['marriage_date'], $tz);
            if (!$occ || !in_array($occ['days_left'], $prefs['reminder_days'], true)) {
                continue;
            }

            $daysLeft = $occ['days_left'];
            $occYmd = str_replace('-', '', $occ['next_occurrence']);
            $notifType = $daysLeft === 0 ? 'event_today' : 'event_reminder';
            $refToken = "anniv_{$idA}_{$idB}_{$occYmd}_{$daysLeft}d";

            $checkTokenStmt->execute([(int)$uId, $notifType, $refToken]);
            if ($checkTokenStmt->fetch()) {
                continue;
            }

            $formattedDate = date('d M', strtotime($occ['next_occurrence']));
            $yearsText = $occ['years'] > 0 ? "{$occ['years']} years" : "wedding anniversary";

            if ($daysLeft === 0) {
                $notifTitle = "💍 Happy Anniversary: {$coupleLabel}!";
                $notifMsg = "Today marks {$yearsText} together for {$coupleLabel}! 🎉 Send your wishes.";
            } elseif ($daysLeft === 1) {
                $notifTitle = "💍 Anniversary Tomorrow: {$coupleLabel}";
                $notifMsg = "{$coupleLabel}'s anniversary ({$yearsText}) is tomorrow ({$formattedDate}).";
            } else {
                $notifTitle = "💍 Anniversary in {$daysLeft} Days: {$coupleLabel}";
                $notifMsg = "{$coupleLabel}'s anniversary is on {$formattedDate} ({$yearsText}).";
            }

            $insertNotifStmt->execute([(int)$uId, $notifTitle, $notifMsg, $notifType, $refToken]);
            sendFcmNotification([(int)$uId], $notifTitle, $notifMsg, [
                'type'            => $notifType,
                'reference_token' => $refToken,
                'family_id'       => (string)$famId,
            ]);
            $totalPushes++;
        }
    }

    // ────────────────────────────────────────────────────────────────────────────
    // 3️⃣ FAMILY FUNCTIONS & RECURRING LIFE EVENTS (7d, 3d, 1d, Same Day)
    // ────────────────────────────────────────────────────────────────────────────
    $events = $pdo->query("
        SELECT e.id, e.event_category, e.title, e.description, e.event_date,
               e.venue_name, e.location, e.emoji, e.audience_type, e.member_id,
               e.is_recurring, e.recurrence_type, e.status
        FROM life_events e
        WHERE e.iddelete = 0
          AND e.event_date IS NOT NULL
          AND COALESCE(e.status, 'scheduled') != 'cancelled'
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($events as $ev) {
        $eventId = (int)$ev['id'];
        $category = normalizeEventCategory($ev['event_category'] ?? null, $ev['title'], $ev['description'], $ev['emoji']);

        // Skip auto-generated member birthday rows when dynamic member birthday already handles this member
        if ($category === 'birthday' && !empty($ev['member_id']) && isset($birthdayMemberIds[(int)$ev['member_id']])) {
            continue;
        }

        $isRecurring = ((int)($ev['is_recurring'] ?? 0) === 1)
            || ($ev['recurrence_type'] ?? 'none') === 'yearly'
            || in_array($category, ['birthday', 'anniversary'], true);

        // Determine audience users
        $targetUserIds = [];
        if ($ev['audience_type'] === 'everyone') {
            $targetUserIds = $allActiveUserIds;
        } elseif ($ev['audience_type'] === 'family') {
            $fStmt = $pdo->prepare("
                SELECT DISTINCT user_id FROM family_memberships
                WHERE family_id IN (SELECT family_id FROM life_event_families WHERE event_id = ?)
                  AND status = 'active'
            ");
            $fStmt->execute([$eventId]);
            $targetUserIds = $fStmt->fetchAll(PDO::FETCH_COLUMN);
        } elseif ($ev['audience_type'] === 'members') {
            $mStmt = $pdo->prepare("
                SELECT DISTINCT user_id FROM user_member_links
                WHERE member_id IN (SELECT member_id FROM life_event_members WHERE event_id = ?)
            ");
            $mStmt->execute([$eventId]);
            $targetUserIds = $mStmt->fetchAll(PDO::FETCH_COLUMN);
        }

        $emoji = $ev['emoji'] ?: ($category === 'festival' ? '🪔' : '🗓');
        $venue = $ev['venue_name'] ?: ($ev['location'] ?: '');
        $loc = $venue !== '' ? " at {$venue}" : "";

        foreach ($targetUserIds as $uId) {
            $uId = (int)$uId;
            $prefs = $getPrefs($uId);

            if ($category === 'birthday' && !$prefs['birthday_reminders']) {
                continue;
            }
            if ($category === 'anniversary' && !$prefs['anniversary_reminders']) {
                continue;
            }
            if ($category === 'festival' && !$prefs['festival_reminders']) {
                continue;
            }
            if (!in_array($category, ['birthday', 'anniversary', 'festival'], true) && !$prefs['event_reminders']) {
                continue;
            }

            $tz = new DateTimeZone($prefs['timezone']);
            $todayDt = new DateTimeImmutable('today', $tz);

            if ($isRecurring) {
                $occ = computeNextOccurrenceData((string)$ev['event_date'], $tz);
                if (!$occ) {
                    continue;
                }
                $occDate = $occ['next_occurrence'];
                $daysLeft = $occ['days_left'];
            } else {
                $rawDate = substr(trim((string)$ev['event_date']), 0, 10);
                $evDt = DateTimeImmutable::createFromFormat('Y-m-d', $rawDate, $tz);
                if (!$evDt || $evDt < $todayDt) {
                    continue;
                }
                $occDate = $rawDate;
                $daysLeft = (int)$todayDt->diff($evDt)->format('%a');
            }

            if (!in_array($daysLeft, $prefs['reminder_days'], true)) {
                continue;
            }

            $occYmd = str_replace('-', '', $occDate);
            $notifType = $daysLeft === 0 ? 'event_today' : 'event_reminder';
            $refToken = "ev_{$eventId}_{$occYmd}_{$daysLeft}d";

            $checkTokenStmt->execute([$uId, $notifType, $refToken]);
            if ($checkTokenStmt->fetch()) {
                continue;
            }

            $formattedDate = date('d M Y', strtotime($occDate));
            if ($daysLeft === 0) {
                $notifTitle = "{$emoji} Today: {$ev['title']}";
                $notifMsg = "Today is '{$ev['title']}'{$loc}! Tap to view event details.";
            } elseif ($daysLeft === 1) {
                $notifTitle = "{$emoji} Tomorrow: {$ev['title']}";
                $notifMsg = "'{$ev['title']}' is tomorrow ({$formattedDate}){$loc}. Tap to view details.";
            } else {
                $notifTitle = "{$emoji} In {$daysLeft} Days: {$ev['title']}";
                $notifMsg = "'{$ev['title']}' is coming up on {$formattedDate}{$loc}. Tap to view details.";
            }

            $insertNotifStmt->execute([$uId, $notifTitle, $notifMsg, $notifType, $refToken]);
            sendFcmNotification([$uId], $notifTitle, $notifMsg, [
                'type'            => $notifType,
                'event_id'        => (string)$eventId,
                'reference_token' => $refToken,
            ]);
            $totalPushes++;
        }
    }

    // ────────────────────────────────────────────────────────────────────────────
    // 4️⃣ EXPIRING DOCUMENTS & UNPAID BILLS (Expiring within 3 days)
    // ────────────────────────────────────────────────────────────────────────────
    $expDocsSql = "
        SELECT id, user_id, title, document_type, expiry_date, DATEDIFF(expiry_date, CURDATE()) as days_left
        FROM documents
        WHERE isdelete = 0
          AND expiry_date IS NOT NULL
          AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
    ";
    $expDocs = $pdo->query($expDocsSql)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($expDocs as $doc) {
        $uId = (int)$doc['user_id'];
        $prefs = $getPrefs($uId);
        if (!$prefs['document_reminders']) {
            continue;
        }

        $docId = (int)$doc['id'];
        $days = (int)$doc['days_left'];
        $daysStr = $days === 0 ? "today" : ($days === 1 ? "tomorrow" : "in {$days} days");

        $notifTitle = "📄 Document Expiry Alert: {$doc['title']}";
        $notifMsg   = "Your {$doc['document_type']} document '{$doc['title']}' expires {$daysStr}. Tap to view.";

        $checkDailyTokenStmt->execute([$uId, 'document_expiring', (string)$docId]);
        if (!$checkDailyTokenStmt->fetch()) {
            $insertNotifStmt->execute([$uId, $notifTitle, $notifMsg, 'document_expiring', (string)$docId]);
            sendFcmNotification([$uId], $notifTitle, $notifMsg, [
                'type'            => 'document_expiring',
                'document_id'     => (string)$docId,
                'reference_token' => (string)$docId,
            ]);
            $totalPushes++;
        }
    }

    $dueBillsSql = "
        SELECT d.id AS doc_id, d.user_id, d.title, b.vendor_name, b.total_amount, b.due_date, b.currency,
               DATEDIFF(b.due_date, CURDATE()) AS days_left
        FROM bills b
        JOIN documents d ON d.id = b.document_id
        WHERE d.isdelete = 0
          AND b.payment_status = 'unpaid'
          AND b.due_date IS NOT NULL
          AND b.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
    ";
    $dueBills = $pdo->query($dueBillsSql)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($dueBills as $b) {
        $uId = (int)$b['user_id'];
        $prefs = $getPrefs($uId);
        if (!$prefs['document_reminders']) {
            continue;
        }

        $docId = (int)$b['doc_id'];
        $days = (int)$b['days_left'];
        $vendor = $b['vendor_name'] ?: $b['title'];
        $curr = $b['currency'] ?: '₹';
        $dueStr = $days === 0 ? "today" : ($days === 1 ? "tomorrow" : "in {$days} days");

        $notifTitle = "💰 Bill Due {$dueStr}: {$vendor}";
        $notifMsg   = "Payment of {$curr}{$b['total_amount']} is due {$dueStr}. Tap to view.";

        $checkDailyTokenStmt->execute([$uId, 'document_reminder', (string)$docId]);
        if (!$checkDailyTokenStmt->fetch()) {
            $insertNotifStmt->execute([$uId, $notifTitle, $notifMsg, 'document_reminder', (string)$docId]);
            sendFcmNotification([$uId], $notifTitle, $notifMsg, [
                'type'            => 'document_reminder',
                'document_id'     => (string)$docId,
                'reference_token' => (string)$docId,
            ]);
            $totalPushes++;
        }
    }

    response(true, "Daily reminders executed successfully", [
        'pushes_dispatched' => $totalPushes,
        'timestamp'         => $now,
    ]);
} catch (Throwable $e) {
    error_log("[Reminders Error] " . $e->getMessage());
    response(false, "Failed to send reminders: " . $e->getMessage(), null, 500);
}
