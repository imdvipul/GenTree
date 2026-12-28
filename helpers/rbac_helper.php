<?php

require_once __DIR__ . "/response.php";

/**
 * Returns all active family IDs the user belongs to.
 */
function getUserAuthorizedFamilyIds(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare("
        SELECT family_id
        FROM family_memberships
        WHERE user_id = ?
          AND (status = 'active' OR status IS NULL OR status = '')
    ");
    $stmt->execute([$userId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    return array_values(array_unique(array_filter($ids)));
}

/**
 * Returns the user's normalized role in a family, or null if not an active member.
 */
function getFamilyMembershipRole(PDO $pdo, int $userId, int $familyId): ?string {
    if ($userId <= 0 || $familyId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT role
        FROM family_memberships
        WHERE family_id = ?
          AND user_id = ?
          AND (status = 'active' OR status IS NULL OR status = '')
        LIMIT 1
    ");
    $stmt->execute([$familyId, $userId]);
    $role = $stmt->fetchColumn();
    if ($role === false || $role === null) {
        return null;
    }
    return strtolower(trim((string)$role));
}

/**
 * Enforces that $userId is an active member of $familyId with one of $allowedRoles.
 */
function requireFamilyMembership(
    PDO $pdo,
    int $userId,
    int $familyId,
    array $allowedRoles = ['owner', 'editor', 'member', 'viewer', 'admin'],
    string $denyMessage = 'You do not have permission to access this family'
): string {
    $role = getFamilyMembershipRole($pdo, $userId, $familyId);
    if ($role === null) {
        response(false, $denyMessage, null, 403);
    }

    $normalizedAllowed = array_map('strtolower', $allowedRoles);
    // Treat 'admin' equivalently to 'owner' when legacy rows use 'admin'
    if ($role === 'admin' && in_array('owner', $normalizedAllowed, true)) {
        return $role;
    }
    if (!in_array($role, $normalizedAllowed, true)) {
        response(false, $denyMessage, null, 403);
    }

    return $role;
}

/**
 * Checks whether $userId is permitted to view/manage $memberId (via shared family or creator link).
 */
function canAccessMember(
    PDO $pdo,
    int $userId,
    int $memberId,
    array $allowedRoles = ['owner', 'editor', 'member', 'viewer', 'admin']
): bool {
    if ($userId <= 0 || $memberId <= 0) {
        return false;
    }

    // 1. Direct creator ownership
    $creatorStmt = $pdo->prepare("
        SELECT 1
        FROM family_members
        WHERE id = ? AND user_id = ? AND iddelete = 0
        LIMIT 1
    ");
    $creatorStmt->execute([$memberId, $userId]);
    if ($creatorStmt->fetchColumn()) {
        return true;
    }

    // 2. Shared family membership with allowed role
    $stmt = $pdo->prepare("
        SELECT fmship.role
        FROM user_member_links uml
        JOIN family_memberships fmship ON fmship.family_id = uml.family_id
        WHERE uml.member_id = ?
          AND fmship.user_id = ?
          AND (fmship.status = 'active' OR fmship.status IS NULL OR fmship.status = '')
    ");
    $stmt->execute([$memberId, $userId]);
    $roles = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $normalizedAllowed = array_map('strtolower', $allowedRoles);
    foreach ($roles as $role) {
        $r = strtolower(trim((string)$role));
        if ($r === 'admin' && in_array('owner', $normalizedAllowed, true)) {
            return true;
        }
        if (in_array($r, $normalizedAllowed, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Enforces member access or responds 403.
 */
function requireMemberAccess(
    PDO $pdo,
    int $userId,
    int $memberId,
    array $allowedRoles = ['owner', 'editor', 'member', 'viewer', 'admin'],
    string $denyMessage = 'You do not have permission to access this member'
): void {
    if (!canAccessMember($pdo, $userId, $memberId, $allowedRoles)) {
        response(false, $denyMessage, null, 403);
    }
}

/**
 * Checks whether $userId is creator or an owner/editor of any family attached to $eventId.
 */
function canManageEvent(PDO $pdo, int $userId, int $eventId): bool {
    if ($userId <= 0 || $eventId <= 0) {
        return false;
    }

    // Creator member linked to user
    $stmt = $pdo->prepare("
        SELECT 1
        FROM life_events e
        JOIN user_member_links uml ON uml.member_id = e.member_id
        WHERE e.id = ? AND e.iddelete = 0 AND uml.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$eventId, $userId]);
    if ($stmt->fetchColumn()) {
        return true;
    }

    // Family owner/editor on the event's family audience
    $famStmt = $pdo->prepare("
        SELECT 1
        FROM life_event_families lef
        JOIN family_memberships fmship ON fmship.family_id = lef.family_id
        WHERE lef.event_id = ?
          AND fmship.user_id = ?
          AND LOWER(fmship.role) IN ('owner', 'editor', 'admin')
          AND (fmship.status = 'active' OR fmship.status IS NULL OR fmship.status = '')
        LIMIT 1
    ");
    $famStmt->execute([$eventId, $userId]);
    return (bool)$famStmt->fetchColumn();
}

/**
 * Validates uploaded image/document files using extension, size, and finfo magic-byte MIME check.
 * Returns normalized ['ext' => ..., 'mime' => ...].
 */
function validateSafeUpload(array $file, array $extToMimes, int $maxBytes): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        response(false, "Upload error occurred", null, 400);
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        $mb = round($maxBytes / (1024 * 1024), 1);
        response(false, "File size must be under {$mb}MB", null, 400);
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($extToMimes[$ext])) {
        response(false, "Unsupported file format", null, 400);
    }

    $tmpName = $file['tmp_name'] ?? '';
    if (!$tmpName || !is_uploaded_file($tmpName)) {
        response(false, "Invalid uploaded file", null, 400);
    }

    $detectedMime = $file['type'] ?? '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = finfo_file($finfo, $tmpName);
            finfo_close($finfo);
            if ($mime) {
                $detectedMime = $mime;
            }
        }
    }

    if (!in_array($detectedMime, $extToMimes[$ext], true)) {
        response(false, "File content does not match allowed file type", null, 400);
    }

    return [
        'ext'  => $ext,
        'mime' => $detectedMime,
    ];
}
