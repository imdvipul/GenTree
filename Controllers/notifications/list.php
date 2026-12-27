<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/fcm_helper.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";
require_once __DIR__ . "/../../helpers/celebration_helper.php";

$user = getAuthUser();
if (!$user || !isset($user['id'])) {
    response(false, "Unauthorized", null, 401);
}

$userId = (int)$user['id'];
ensureCelebrationsSchema($pdo);
$prefs = getUserNotificationPreferences($pdo, $userId);
$tz = new DateTimeZone($prefs['timezone']);
$todayDt = new DateTimeImmutable('today', $tz);

try {
    // ── 1. Fetch User's Accessible Families & Linked Members ──────────────────
    $stmt = $pdo->prepare("SELECT family_id FROM family_memberships WHERE user_id = ? AND status = 'active'");
    $stmt->execute([$userId]);
    $userFamilyIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("SELECT member_id FROM user_member_links WHERE user_id = ?");
    $stmt->execute([$userId]);
    $userMemberIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $checkTokenStmt = $pdo->prepare("
        SELECT id FROM notifications
        WHERE user_id = ? AND type = ? AND reference_token = ?
        LIMIT 1
    ");

    $insertNotifStmt = $pdo->prepare("
        INSERT INTO notifications (user_id, title, message, type, reference_token, is_read)
        VALUES (?, ?, ?, ?, ?, 0)
    ");

    $birthdayMemberIds = [];

    // ── 2. Sync Dynamic Member Birthdays & Couple Anniversaries ──────────────
    if (!empty($userFamilyIds)) {
        $inFam = implode(',', array_map('intval', $userFamilyIds));

        $bdayRows = $pdo->query("
            SELECT DISTINCT fm.id, fm.first_name, fm.last_name, fm.birth_date
            FROM family_members fm
            JOIN user_member_links uml ON uml.member_id = fm.id
            WHERE uml.family_id IN ($inFam)
              AND fm.iddelete = 0
              AND fm.birth_date IS NOT NULL
              AND fm.birth_date != '0000-00-00'
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($bdayRows as $bm) {
            $memberId = (int)$bm['id'];
            $birthdayMemberIds[$memberId] = true;

            if (!$prefs['birthday_reminders']) {
                continue;
            }

            $occ = computeNextOccurrenceData((string)$bm['birth_date'], $tz);
            if (!$occ || !in_array($occ['days_left'], $prefs['reminder_days'], true)) {
                continue;
            }

            $daysLeft = $occ['days_left'];
            $occYmd = str_replace('-', '', $occ['next_occurrence']);
            $notifType = $daysLeft === 0 ? 'event_today' : 'event_reminder';
            $refToken = "bday_{$memberId}_{$occYmd}_{$daysLeft}d";

            $checkTokenStmt->execute([$userId, $notifType, $refToken]);
            if ($checkTokenStmt->fetch()) {
                continue;
            }

            $fullName = trim($bm['first_name'] . ' ' . ($bm['last_name'] ?? ''));
            $formattedDate = date('d M', strtotime($occ['next_occurrence']));
            $ageStr = $occ['years'] > 0 ? " (turning {$occ['years']})" : "";

            if ($daysLeft === 0) {
                $notifTitle = "🎂 Today is {$bm['first_name']}'s Birthday!";
                $notifMsg = "Wish {$fullName} a wonderful birthday today{$ageStr}! 🎉";
            } elseif ($daysLeft === 1) {
                $notifTitle = "🎂 Birthday Tomorrow: {$bm['first_name']}";
                $notifMsg = "{$fullName}'s birthday is tomorrow ({$formattedDate}){$ageStr}!";
            } else {
                $notifTitle = "🎂 Birthday in {$daysLeft} Days: {$bm['first_name']}";
                $notifMsg = "{$fullName}'s birthday is on {$formattedDate}{$ageStr}.";
            }

            $insertNotifStmt->execute([$userId, $notifTitle, $notifMsg, $notifType, $refToken]);
            sendFcmNotification([$userId], $notifTitle, $notifMsg, [
                'type'            => $notifType,
                'reference_token' => $refToken,
                'member_id'       => (string)$memberId,
            ]);
        }

        if ($prefs['anniversary_reminders']) {
            $annivRows = $pdo->query("
                SELECT r.person_id, r.related_person_id, r.marriage_date,
                       p1.first_name AS p1_first, p1.last_name AS p1_last,
                       p2.first_name AS p2_first, p2.last_name AS p2_last
                FROM relationships r
                JOIN family_members p1 ON p1.id = r.person_id AND p1.iddelete = 0
                JOIN family_members p2 ON p2.id = r.related_person_id AND p2.iddelete = 0
                WHERE r.family_id IN ($inFam)
                  AND r.relation_type = 'spouse'
                  AND r.is_active = 1
                  AND r.marriage_date IS NOT NULL
                  AND r.marriage_date != '0000-00-00'
            ")->fetchAll(PDO::FETCH_ASSOC);

            $seenCouples = [];
            foreach ($annivRows as $row) {
                $idA = min((int)$row['person_id'], (int)$row['related_person_id']);
                $idB = max((int)$row['person_id'], (int)$row['related_person_id']);
                if (isset($seenCouples["{$idA}_{$idB}"])) {
                    continue;
                }
                $seenCouples["{$idA}_{$idB}"] = true;

                $occ = computeNextOccurrenceData((string)$row['marriage_date'], $tz);
                if (!$occ || !in_array($occ['days_left'], $prefs['reminder_days'], true)) {
                    continue;
                }

                $daysLeft = $occ['days_left'];
                $occYmd = str_replace('-', '', $occ['next_occurrence']);
                $notifType = $daysLeft === 0 ? 'event_today' : 'event_reminder';
                $refToken = "anniv_{$idA}_{$idB}_{$occYmd}_{$daysLeft}d";

                $checkTokenStmt->execute([$userId, $notifType, $refToken]);
                if ($checkTokenStmt->fetch()) {
                    continue;
                }

                $nameA = trim($row['p1_first'] . ' ' . ($row['p1_last'] ?? ''));
                $nameB = trim($row['p2_first'] . ' ' . ($row['p2_last'] ?? ''));
                $coupleLabel = "{$nameA} & {$nameB}";
                $formattedDate = date('d M', strtotime($occ['next_occurrence']));
                $yearsText = $occ['years'] > 0 ? "{$occ['years']} years" : "anniversary";

                if ($daysLeft === 0) {
                    $notifTitle = "💍 Happy Anniversary: {$coupleLabel}!";
                    $notifMsg = "Today marks {$yearsText} together for {$coupleLabel}! 🎉";
                } elseif ($daysLeft === 1) {
                    $notifTitle = "💍 Anniversary Tomorrow: {$coupleLabel}";
                    $notifMsg = "{$coupleLabel}'s anniversary ({$yearsText}) is tomorrow ({$formattedDate}).";
                } else {
                    $notifTitle = "💍 Anniversary in {$daysLeft} Days: {$coupleLabel}";
                    $notifMsg = "{$coupleLabel}'s anniversary is on {$formattedDate} ({$yearsText}).";
                }

                $insertNotifStmt->execute([$userId, $notifTitle, $notifMsg, $notifType, $refToken]);
                sendFcmNotification([$userId], $notifTitle, $notifMsg, [
                    'type'            => $notifType,
                    'reference_token' => $refToken,
                ]);
            }
        }
    }

    // ── 3. Sync Family Functions & Recurring Life Events ─────────────────────
    $eventConditions = [
        "e.iddelete = 0",
        "e.event_date IS NOT NULL",
        "COALESCE(e.status, 'scheduled') != 'cancelled'"
    ];

    $audienceClauses = ["e.audience_type = 'everyone'"];
    if (!empty($userFamilyIds)) {
        $inFam = implode(',', array_map('intval', $userFamilyIds));
        $audienceClauses[] = "(e.audience_type = 'family' AND e.id IN (SELECT event_id FROM life_event_families WHERE family_id IN ($inFam)))";
    }
    if (!empty($userMemberIds)) {
        $inMem = implode(',', array_map('intval', $userMemberIds));
        $audienceClauses[] = "(e.audience_type = 'members' AND e.id IN (SELECT event_id FROM life_event_members WHERE member_id IN ($inMem)))";
    }
    $eventConditions[] = "(" . implode(' OR ', $audienceClauses) . ")";

    $eventSql = "
        SELECT e.id, e.event_category, e.title, e.description, e.event_date,
               e.venue_name, e.location, e.emoji, e.member_id, e.is_recurring, e.recurrence_type
        FROM life_events e
        WHERE " . implode(' AND ', $eventConditions);
    $eventStmt = $pdo->query($eventSql);
    $events = $eventStmt ? $eventStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    foreach ($events as $ev) {
        $eventId = (int)$ev['id'];
        $category = normalizeEventCategory($ev['event_category'] ?? null, $ev['title'], $ev['description'], $ev['emoji']);

        if ($category === 'birthday' && !empty($ev['member_id']) && isset($birthdayMemberIds[(int)$ev['member_id']])) {
            continue;
        }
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

        $isRecurring = ((int)($ev['is_recurring'] ?? 0) === 1)
            || ($ev['recurrence_type'] ?? 'none') === 'yearly'
            || in_array($category, ['birthday', 'anniversary'], true);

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

        $checkTokenStmt->execute([$userId, $notifType, $refToken]);
        if ($checkTokenStmt->fetch()) {
            continue;
        }

        $emoji = $ev['emoji'] ?: ($category === 'festival' ? '🪔' : '🗓');
        $venue = $ev['venue_name'] ?: ($ev['location'] ?: '');
        $loc = $venue !== '' ? " at {$venue}" : "";
        $formattedDate = date('d M Y', strtotime($occDate));

        if ($daysLeft === 0) {
            $notifTitle = "{$emoji} Today: " . $ev['title'];
            $notifMsg = "Today is '" . $ev['title'] . "'{$loc}. Tap to view details.";
        } elseif ($daysLeft === 1) {
            $notifTitle = "{$emoji} Tomorrow: " . $ev['title'];
            $notifMsg = "'" . $ev['title'] . "' is tomorrow ({$formattedDate}){$loc}.";
        } else {
            $notifTitle = "{$emoji} In {$daysLeft} Days: " . $ev['title'];
            $notifMsg = "'" . $ev['title'] . "' is coming up on {$formattedDate}{$loc}.";
        }

        $insertNotifStmt->execute([$userId, $notifTitle, $notifMsg, $notifType, $refToken]);
        sendFcmNotification([$userId], $notifTitle, $notifMsg, [
            'type'            => $notifType,
            'event_id'        => (string)$eventId,
            'reference_token' => $refToken,
        ]);
    }

    // ── 4. Sync Expiring Documents & Bills Due ──────────────────────────────
    if ($prefs['document_reminders']) {
        $docStmt = $pdo->prepare("
            SELECT id, title, document_type, expiry_date, DATEDIFF(expiry_date, CURDATE()) as days_left
            FROM documents
            WHERE user_id = ?
              AND isdelete = 0
              AND expiry_date IS NOT NULL
              AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
        ");
        $docStmt->execute([$userId]);
        $expiringDocs = $docStmt->fetchAll(PDO::FETCH_ASSOC);

        $checkDocNotifStmt = $pdo->prepare("
            SELECT id FROM notifications
            WHERE user_id = ? AND type = 'document_expiring' AND reference_token = ?
              AND created_at >= DATE_SUB(NOW(), INTERVAL 5 DAY)
            LIMIT 1
        ");

        foreach ($expiringDocs as $d) {
            $checkDocNotifStmt->execute([$userId, (string)$d['id']]);
            if (!$checkDocNotifStmt->fetch()) {
                $daysLeft = (int)$d['days_left'];
                $daysStr = $daysLeft === 0
                    ? "expires today!"
                    : ($daysLeft === 1 ? "expires tomorrow!" : "expires in {$daysLeft} days (on " . date("d M Y", strtotime($d['expiry_date'])) . ").");

                $insertNotifStmt->execute([
                    $userId,
                    "📄 Document Expiring: " . $d['title'],
                    "{$d['title']} ({$d['document_type']}) {$daysStr}",
                    'document_expiring',
                    (string)$d['id'],
                ]);
            }
        }

        $billStmt = $pdo->prepare("
            SELECT d.id as doc_id, d.title, b.vendor_name, b.total_amount, b.due_date, b.currency,
                   DATEDIFF(b.due_date, CURDATE()) as days_left
            FROM bills b
            JOIN documents d ON d.id = b.document_id
            WHERE d.user_id = ?
              AND d.isdelete = 0
              AND b.payment_status = 'unpaid'
              AND b.due_date IS NOT NULL
              AND b.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
        ");
        $billStmt->execute([$userId]);
        $dueBills = $billStmt->fetchAll(PDO::FETCH_ASSOC);

        $checkBillNotifStmt = $pdo->prepare("
            SELECT id FROM notifications
            WHERE user_id = ? AND type = 'document_reminder' AND reference_token = ?
              AND created_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
            LIMIT 1
        ");

        foreach ($dueBills as $b) {
            $checkBillNotifStmt->execute([$userId, (string)$b['doc_id']]);
            if (!$checkBillNotifStmt->fetch()) {
                $vendor = $b['vendor_name'] ?: $b['title'];
                $curr = $b['currency'] ?: '₹';
                $dueDateFormatted = date("d M Y", strtotime($b['due_date']));
                $insertNotifStmt->execute([
                    $userId,
                    "💰 Bill Due Soon: {$vendor}",
                    "Payment of {$curr}{$b['total_amount']} is due on {$dueDateFormatted}.",
                    'document_reminder',
                    (string)$b['doc_id'],
                ]);
            }
        }
    }
} catch (Exception $e) {
    error_log("Notification sync error: " . $e->getMessage());
}

// ── 5. Fetch Final Notifications List ────────────────────────────────────────
$stmt = $pdo->prepare("
    SELECT id, title, message, type, is_read, reference_token,
           created_at,
           UNIX_TIMESTAMP(created_at) as timestamp,
           DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%s+05:30') as created_at_iso
    FROM notifications
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 100
");
$stmt->execute([$userId]);
$response = $stmt->fetchAll(PDO::FETCH_ASSOC);

response(true, "Notifications fetched", $response);
