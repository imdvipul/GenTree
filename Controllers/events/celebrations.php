<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/schema_helper.php";
require_once __DIR__ . "/../../helpers/celebration_helper.php";

$user = getAuthUser();
if (!$user || empty($user['id'])) {
    response(false, "Unauthorized", null, 401);
}

$userId = (int)$user['id'];
ensureCelebrationsSchema($pdo);

$input = json_decode(file_get_contents("php://input"), true) ?? [];
$filterFamilyId = isset($input['family_id']) ? (int)$input['family_id'] : null;
$daysAheadWindow = isset($input['days_ahead']) ? max(0, min(366, (int)$input['days_ahead'])) : 366;

$prefs = getUserNotificationPreferences($pdo, $userId);
$tzId = isValidTimezoneId($input['timezone'] ?? null) ? $input['timezone'] : $prefs['timezone'];
$tz = new DateTimeZone($tzId);

try {
    // 1. Authorized accessible families for this user
    $famStmt = $pdo->prepare("
        SELECT f.id, f.name
        FROM family_memberships fm
        JOIN families f ON f.id = fm.family_id
        WHERE fm.user_id = ?
          AND fm.status = 'active'
          AND f.iddelete = 0
    ");
    $famStmt->execute([$userId]);
    $accessibleFamilies = $famStmt->fetchAll(PDO::FETCH_ASSOC);

    $familyNameMap = [];
    foreach ($accessibleFamilies as $fam) {
        $familyNameMap[(int)$fam['id']] = $fam['name'];
    }

    if ($filterFamilyId !== null && $filterFamilyId > 0) {
        if (!isset($familyNameMap[$filterFamilyId])) {
            response(false, "You do not have access to this family", null, 403);
        }
        $targetFamilyIds = [$filterFamilyId];
    } else {
        $targetFamilyIds = array_keys($familyNameMap);
    }

    if (empty($targetFamilyIds)) {
        response(true, "Celebrations loaded", [
            "timezone" => $tzId,
            "today" => [
                "birthdays" => [],
                "anniversaries" => [],
            ],
            "this_week" => [
                "birthdays" => [],
                "anniversaries" => [],
            ],
            "upcoming_birthdays" => [],
            "upcoming_anniversaries" => [],
        ]);
    }

    $inFam = implode(',', array_map('intval', $targetFamilyIds));

    // 2. Dynamically compute Birthdays from family_members.birth_date
    $memberStmt = $pdo->query("
        SELECT
            fm.id,
            fm.first_name,
            fm.last_name,
            fm.gender,
            fm.birth_date,
            fm.avatar_url,
            MIN(uml.family_id) AS family_id
        FROM family_members fm
        JOIN user_member_links uml ON uml.member_id = fm.id
        WHERE uml.family_id IN ($inFam)
          AND fm.iddelete = 0
          AND fm.birth_date IS NOT NULL
          AND fm.birth_date != '0000-00-00'
        GROUP BY fm.id, fm.first_name, fm.last_name, fm.gender, fm.birth_date, fm.avatar_url
    ");
    $memberRows = $memberStmt ? $memberStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $upcomingBirthdays = [];
    $todayBirthdays = [];
    $weekBirthdays = [];

    foreach ($memberRows as $m) {
        $occ = computeNextOccurrenceData((string)$m['birth_date'], $tz);
        if (!$occ || $occ['days_left'] > $daysAheadWindow) {
            continue;
        }

        $famId = (int)$m['family_id'];
        $item = [
            "member_id"       => (int)$m['id'],
            "family_id"       => $famId,
            "family_name"     => $familyNameMap[$famId] ?? '',
            "first_name"      => $m['first_name'],
            "last_name"       => $m['last_name'],
            "name"            => trim($m['first_name'] . ' ' . ($m['last_name'] ?? '')),
            "gender"          => $m['gender'],
            "avatar_url"      => $m['avatar_url'],
            "birth_date"      => $occ['original_date'],
            "next_occurrence" => $occ['next_occurrence'],
            "days_left"       => $occ['days_left'],
            "turning_age"     => $occ['years'],
            "is_today"        => $occ['is_today'],
        ];

        $upcomingBirthdays[] = $item;
        if ($occ['is_today']) {
            $todayBirthdays[] = $item;
        }
        if ($occ['days_left'] <= 7) {
            $weekBirthdays[] = $item;
        }
    }

    usort($upcomingBirthdays, fn($a, $b) => $a['days_left'] <=> $b['days_left']);
    usort($weekBirthdays, fn($a, $b) => $a['days_left'] <=> $b['days_left']);

    // 3. Dynamically compute Wedding Anniversaries from relationships.marriage_date
    $annivStmt = $pdo->query("
        SELECT
            r.id AS relationship_id,
            r.family_id,
            r.person_id,
            r.related_person_id,
            r.marriage_date,
            p1.first_name AS p1_first, p1.last_name AS p1_last, p1.avatar_url AS p1_avatar,
            p2.first_name AS p2_first, p2.last_name AS p2_last, p2.avatar_url AS p2_avatar
        FROM relationships r
        JOIN family_members p1 ON p1.id = r.person_id AND p1.iddelete = 0
        JOIN family_members p2 ON p2.id = r.related_person_id AND p2.iddelete = 0
        WHERE r.family_id IN ($inFam)
          AND r.relation_type = 'spouse'
          AND r.is_active = 1
          AND r.marriage_date IS NOT NULL
          AND r.marriage_date != '0000-00-00'
    ");
    $annivRows = $annivStmt ? $annivStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $seenCouples = [];
    $upcomingAnniversaries = [];
    $todayAnniversaries = [];
    $weekAnniversaries = [];

    foreach ($annivRows as $row) {
        $idA = min((int)$row['person_id'], (int)$row['related_person_id']);
        $idB = max((int)$row['person_id'], (int)$row['related_person_id']);
        $coupleKey = "{$idA}_{$idB}";
        if (isset($seenCouples[$coupleKey])) {
            continue;
        }
        $seenCouples[$coupleKey] = true;

        $occ = computeNextOccurrenceData((string)$row['marriage_date'], $tz);
        if (!$occ || $occ['days_left'] > $daysAheadWindow) {
            continue;
        }

        $famId = (int)$row['family_id'];
        $nameA = trim($row['p1_first'] . ' ' . ($row['p1_last'] ?? ''));
        $nameB = trim($row['p2_first'] . ' ' . ($row['p2_last'] ?? ''));

        $item = [
            "relationship_id" => (int)$row['relationship_id'],
            "family_id"       => $famId,
            "family_name"     => $familyNameMap[$famId] ?? '',
            "marriage_date"   => $occ['original_date'],
            "next_occurrence" => $occ['next_occurrence'],
            "days_left"       => $occ['days_left'],
            "years_completed" => $occ['years'],
            "is_today"        => $occ['is_today'],
            "couple_title"    => "{$nameA} & {$nameB}",
            "partner_a" => [
                "id"         => (int)$row['person_id'],
                "name"       => $nameA,
                "avatar_url" => $row['p1_avatar'],
            ],
            "partner_b" => [
                "id"         => (int)$row['related_person_id'],
                "name"       => $nameB,
                "avatar_url" => $row['p2_avatar'],
            ],
        ];

        $upcomingAnniversaries[] = $item;
        if ($occ['is_today']) {
            $todayAnniversaries[] = $item;
        }
        if ($occ['days_left'] <= 7) {
            $weekAnniversaries[] = $item;
        }
    }

    usort($upcomingAnniversaries, fn($a, $b) => $a['days_left'] <=> $b['days_left']);
    usort($weekAnniversaries, fn($a, $b) => $a['days_left'] <=> $b['days_left']);

    response(true, "Celebrations loaded", [
        "timezone" => $tzId,
        "today" => [
            "birthdays"     => $todayBirthdays,
            "anniversaries" => $todayAnniversaries,
        ],
        "this_week" => [
            "birthdays"     => $weekBirthdays,
            "anniversaries" => $weekAnniversaries,
        ],
        "upcoming_birthdays"     => $upcomingBirthdays,
        "upcoming_anniversaries" => $upcomingAnniversaries,
    ]);
} catch (Throwable $e) {
    error_log("[events/celebrations Error] " . $e->getMessage());
    response(false, "Failed to load celebrations", ["error" => $e->getMessage()], 500);
}
