<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

$user = getAuthUser();
$input = json_decode(file_get_contents("php://input"), true);

/* ================= INPUT ================= */
$familyId  = (int)($input['family_id'] ?? 0);
$page      = max(1, (int)($input['page'] ?? 1));
$limit     = min(100, max(1, (int)($input['limit'] ?? 20)));
$search    = trim($input['search'] ?? '');
$sortBy    = $input['sort_by'] ?? 'name';
$sortOrder = strtolower($input['sort_order'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

if (!$familyId) {
    response(false, "Family ID is required", null, 400);
}

/* ================= AUTHORIZATION & RATE LIMIT ================= */
requireFamilyMembership($pdo, (int)$user['id'], $familyId);

if ($search !== '') {
    enforceRateLimit($pdo, 'members_search', 60, 60, (int)$user['id']);
}

$offset = ($page - 1) * $limit;

/* ================= FIND DEFAULT VIEWPOINT (ONCE) ================= */
$stmt = $pdo->prepare("
    SELECT member_id
    FROM user_member_links
    WHERE user_id = ? AND family_id = ?
    LIMIT 1
");
$stmt->execute([$user['id'], $familyId]);
$viewerId = $stmt->fetchColumn();
$viewerId = $viewerId ? (int)$viewerId : null;

/* ================= SORT MAP (STRICT ALLOWLIST) ================= */
$sortMap = [
    'name'       => "fm.first_name",
    'nickname'   => "fm.nickname",
    'gender'     => "fm.gender",
    'birth_date' => "fm.birth_date"
];
$orderBy = $sortMap[$sortBy] ?? "fm.first_name";

/* ================= SEARCH ================= */
$whereSearch = "";
$params = [$familyId];

if ($search !== "") {
    $whereSearch = "AND (
        fm.first_name LIKE ?
        OR fm.last_name LIKE ?
        OR fm.nickname LIKE ?
    )";
    $like = "%$search%";
    array_push($params, $like, $like, $like);
}

/* ================= MAIN QUERY (PAGINATED, NO CORRELATED N+1 SUBQUERIES) ================= */
$sql = "
SELECT
    fm.id,
    fm.first_name,
    fm.last_name,
    fm.nickname,
    fm.gender,
    fm.birth_date,
    fm.avatar_url
FROM family_members fm
JOIN user_member_links uml ON uml.member_id = fm.id
WHERE uml.family_id = ?
  AND fm.iddelete = 0
  $whereSearch
ORDER BY $orderBy $sortOrder
LIMIT ? OFFSET ?
";

$stmt = $pdo->prepare($sql);
$bindIdx = 1;
foreach ($params as $p) {
    $stmt->bindValue($bindIdx++, $p);
}
$stmt->bindValue($bindIdx++, $limit, PDO::PARAM_INT);
$stmt->bindValue($bindIdx, $offset, PDO::PARAM_INT);
$stmt->execute();
$members = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* ================= PRELOAD FAMILY GRAPH ONCE (ELIMINATES ALL N+1 QUERIES) ================= */
$graphStmt = $pdo->prepare("
    SELECT person_id, related_person_id, relation_type
    FROM relationships
    WHERE family_id = ?
      AND is_active = 1
");
$graphStmt->execute([$familyId]);
$allRels = $graphStmt->fetchAll(PDO::FETCH_ASSOC);

$genderStmt = $pdo->prepare("
    SELECT fm.id, fm.gender
    FROM family_members fm
    JOIN user_member_links uml ON uml.member_id = fm.id
    WHERE uml.family_id = ?
      AND fm.iddelete = 0
");
$genderStmt->execute([$familyId]);
$genderMap = [];
foreach ($genderStmt->fetchAll(PDO::FETCH_ASSOC) as $gRow) {
    $genderMap[(int)$gRow['id']] = $gRow['gender'] ?: 'male';
}

$parentsMap  = [];
$childrenMap = [];
$spouseMap   = [];
$directLookup = [];
$kidsCountGlobal = [];
$marriedSetGlobal = [];

// Also compute global is_married / kids_count from relationships for displayed members in 1 batched query
$memberIdsOnPage = array_map(static fn($m) => (int)$m['id'], $members);
if (!empty($memberIdsOnPage)) {
    $inPage = implode(',', array_fill(0, count($memberIdsOnPage), '?'));
    $statStmt = $pdo->prepare("
        SELECT
            person_id,
            MAX(CASE WHEN relation_type = 'spouse' THEN 1 ELSE 0 END) AS has_spouse,
            SUM(CASE WHEN relation_type = 'parent' THEN 1 ELSE 0 END) AS kids_cnt
        FROM relationships
        WHERE person_id IN ($inPage)
          AND is_active = 1
        GROUP BY person_id
    ");
    $statStmt->execute($memberIdsOnPage);
    foreach ($statStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
        $pid = (int)$sRow['person_id'];
        if ((int)$sRow['has_spouse'] > 0) {
            $marriedSetGlobal[$pid] = true;
        }
        $kidsCountGlobal[$pid] = (int)$sRow['kids_cnt'];
    }
}

foreach ($allRels as $r) {
    $from = (int)$r['person_id'];
    $to   = (int)$r['related_person_id'];
    $type = $r['relation_type'];

    $directLookup["{$from}_{$to}"] ??= $type;

    if ($type === 'parent') {
        $childrenMap[$from][] = $to;
        $parentsMap[$to][]    = $from;
    } elseif ($type === 'spouse') {
        $spouseMap[$from] ??= $to;
    }
}

/* ================= IN-MEMORY RELATION HELPERS ================= */
$getParentsMem = static function (int $pid) use (&$parentsMap): array {
    return $parentsMap[$pid] ?? [];
};

$getChildrenMem = static function (int $pid) use (&$childrenMap): array {
    return $childrenMap[$pid] ?? [];
};

$getSpouseMem = static function (int $pid) use (&$spouseMap): ?int {
    return $spouseMap[$pid] ?? null;
};

$getGenderMem = static function (int $pid) use (&$genderMap): string {
    return $genderMap[$pid] ?? 'male';
};

$getSiblingsMem = static function (int $pid) use ($getParentsMem, $getChildrenMem): array {
    $siblings = [];
    foreach ($getParentsMem($pid) as $parentId) {
        foreach ($getChildrenMem($parentId) as $childId) {
            if ($childId !== $pid) {
                $siblings[$childId] = $childId;
            }
        }
    }
    return array_values($siblings);
};

$resolveRelationMem = static function (int $viewerId, int $memberId) use (
    &$directLookup,
    $getParentsMem,
    $getChildrenMem,
    $getSpouseMem,
    $getGenderMem,
    $getSiblingsMem
): string {
    if ($viewerId === $memberId) {
        return "Self";
    }

    $memberGender = $getGenderMem($memberId);

    // Level 1: Direct relationships
    $fwdType = $directLookup["{$viewerId}_{$memberId}"] ?? null;
    $revType = $directLookup["{$memberId}_{$viewerId}"] ?? null;

    if ($fwdType === 'parent') {
        return $memberGender === 'female' ? '👩‍👧 Daughter' : '👦 Son';
    }
    if ($revType === 'parent') {
        return $memberGender === 'female' ? '👩 Mother' : '👨 Father';
    }
    if ($fwdType === 'spouse' || $revType === 'spouse') {
        return $memberGender === 'female' ? '💍 Wife' : '💍 Husband';
    }

    // Level 2: Grandparents & Grandchildren
    $viewerParents = $getParentsMem($viewerId);
    foreach ($viewerParents as $parentId) {
        if (in_array($memberId, $getParentsMem($parentId), true)) {
            return $memberGender === 'female' ? '👵 Grandmother' : '👴 Grandfather';
        }
    }

    $viewerChildren = $getChildrenMem($viewerId);
    foreach ($viewerChildren as $childId) {
        if (in_array($memberId, $getChildrenMem($childId), true)) {
            return $memberGender === 'female' ? '👧‍ Granddaughter' : '👦‍ Grandson';
        }
    }

    // Level 3: Siblings
    $memberParents = $getParentsMem($memberId);
    if (!empty(array_intersect($viewerParents, $memberParents))) {
        return $memberGender === 'female' ? '👭 Sister' : '👬 Brother';
    }

    // Level 4: Nephews / Nieces
    $viewerSiblings = $getSiblingsMem($viewerId);
    foreach ($viewerSiblings as $siblingId) {
        if (in_array($memberId, $getChildrenMem($siblingId), true)) {
            $siblingGender = $getGenderMem($siblingId);
            if ($siblingGender === 'male') {
                return $memberGender === 'female' ? '👧 Niece (Bhatiji)' : '👦 Nephew (Bhatijo)';
            }
            return $memberGender === 'female' ? '👧 Niece (Bhanji)' : '👦 Nephew (Bhanjo)';
        }
    }

    // Level 5: Uncles / Aunts & Cousins (Paternal & Maternal)
    foreach ($viewerParents as $parentId) {
        $isFather = ($getGenderMem($parentId) === 'male');
        $parentSiblings = $getSiblingsMem($parentId);

        foreach ($parentSiblings as $siblingId) {
            if ($siblingId === $memberId) {
                if ($isFather) {
                    return $memberGender === 'female' ? '👩 Paternal Aunt (Foi)' : '👨 Paternal Uncle (Kaka)';
                }
                return $memberGender === 'female' ? '👩 Maternal Aunt (Masi)' : '👨 Maternal Uncle (Mama)';
            }
        }

        foreach ($parentSiblings as $uncleAuntId) {
            $uncleAuntSpouse = $getSpouseMem($uncleAuntId);
            if ($uncleAuntSpouse === $memberId) {
                if ($isFather) {
                    return $memberGender === 'female' ? "👩 Kaki (Uncle's Wife)" : "👨 Fua (Aunt's Husband)";
                }
                return $memberGender === 'female' ? "👩 Mami (Uncle's Wife)" : "👨 Masa (Aunt's Husband)";
            }
        }

        foreach ($parentSiblings as $siblingId) {
            if (in_array($memberId, $getChildrenMem($siblingId), true)) {
                return $memberGender === 'female' ? '👭 Cousin Sister' : '👬 Cousin Brother';
            }
        }
    }

    // Level 6: In-laws
    foreach ($viewerChildren as $childId) {
        if ($getSpouseMem($childId) === $memberId) {
            return $memberGender === 'female' ? '👰 Daughter-in-law (Bahu)' : '🤵 Son-in-law (Jamai)';
        }
    }

    $viewerSpouse = $getSpouseMem($viewerId);
    if ($viewerSpouse) {
        if (in_array($memberId, $getParentsMem($viewerSpouse), true)) {
            return $memberGender === 'female' ? '👵 Mother-in-law' : '👴 Father-in-law';
        }
        if (in_array($memberId, $getSiblingsMem($viewerSpouse), true)) {
            return $memberGender === 'female' ? '👭 Sister-in-law' : '👬 Brother-in-law';
        }
    }

    foreach ($viewerSiblings as $siblingId) {
        if ($getSpouseMem($siblingId) === $memberId) {
            return $memberGender === 'female' ? '👭 Sister-in-law' : '👬 Brother-in-law';
        }
    }

    foreach ($viewerParents as $parentId) {
        foreach ($getSiblingsMem($parentId) as $uncleAuntId) {
            foreach ($getChildrenMem($uncleAuntId) as $cousinId) {
                if ($getSpouseMem($cousinId) === $memberId) {
                    return '👫‍ Cousin-in-law';
                }
            }
        }
    }

    // Level 7: Cousins' children
    foreach ($viewerParents as $parentId) {
        foreach ($getSiblingsMem($parentId) as $uncleAuntId) {
            foreach ($getChildrenMem($uncleAuntId) as $cousinId) {
                if (in_array($memberId, $getChildrenMem($cousinId), true)) {
                    return $memberGender === 'female' ? "👧 Niece (Cousin's Daughter)" : "👦 Nephew (Cousin's Son)";
                }
            }
        }
    }

    return "Extended Family";
};

function calculateAge($birthDate) {
    if (!$birthDate) return "N/A";

    $birth = new DateTime($birthDate);
    $today = new DateTime();

    $interval = $today->diff($birth);

    $years = $interval->y;
    $months = $interval->m;
    $days = $interval->d;

    $ageStr = '';

    if ($years > 0) {
        $ageStr .= $years . 'y ~';
    }
    if ($months > 0) {
        $ageStr .= ($ageStr ? ' ' : '') . $months . 'm ~';
    }
    if ($days > 0 || ($years === 0 && $months === 0)) {
        $ageStr .= ($ageStr ? ' ' : '') . $days . 'd';
    }

    return $ageStr ?: '0d';
}

/* ================= FORMAT DATA ================= */
$data = [];

foreach ($members as $m) {
    $mid = (int)$m['id'];
    $name = trim($m['first_name'] . " " . $m['last_name']);
    $age = calculateAge($m['birth_date']);

    $data[] = [
        "id"                 => $mid,
        "name"               => $name,
        "age"                => $age,
        "relation"           => $viewerId ? $resolveRelationMem($viewerId, $mid) : "Family Member",
        "isSelf"             => ($viewerId === $mid),
        "isMarried"          => isset($marriedSetGlobal[$mid]),
        "kidsCount"          => $kidsCountGlobal[$mid] ?? 0,
        "gender"             => $m['gender'],
        "avatar_url"         => $m['avatar_url'],
        "storiesCount"       => 0,
        "isDefaultViewpoint" => ($viewerId === $mid),
    ];
}

/* ================= TOTAL COUNT ================= */
$countSql = "
SELECT COUNT(*)
FROM family_members fm
JOIN user_member_links uml ON uml.member_id = fm.id
WHERE uml.family_id = ?
  AND fm.iddelete = 0
  $whereSearch
";

$countParams = [$familyId];
if ($search !== "") {
    $like = "%$search%";
    array_push($countParams, $like, $like, $like);
}

$countStmt = $pdo->prepare($countSql);
$countStmt->execute($countParams);
$total = (int)$countStmt->fetchColumn();

/* ================= RESPONSE ================= */
response(true, "Members fetched successfully", [
    "list" => $data,
    "pagination" => [
        "page"        => $page,
        "limit"       => $limit,
        "total"       => $total,
        "total_pages" => (int)ceil($total / $limit),
        "hasMore"     => ($page * $limit) < $total
    ],
    "viewer_id" => $viewerId
]);
