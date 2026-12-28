<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";
require_once __DIR__ . "/../../helpers/fcm_helper.php";

$user = getAuthUser();

if (!$user || empty($user['id'])) {
    response(false, "Unauthorized", null, 401);
}

enforceRateLimit($pdo, 'family_accept_invite', 20, 60, (int)$user['id']);

$input = json_decode(file_get_contents("php://input"), true);
$token = $input['token'] ?? null;

if (!$token) {
    response(false, "Invite token required", null, 400);
}

/* ---------------- FETCH INVITE ---------------- */
$stmt = $pdo->prepare("
    SELECT * FROM family_invites
    WHERE token = ?
      AND (expires_at IS NULL OR expires_at > NOW())
    LIMIT 1
");
$stmt->execute([$token]);
$invite = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invite) {
    response(false, "Invalid or expired invite", null, 400);
}

/* ---------------- ALREADY MEMBER CHECK ---------------- */
$stmt = $pdo->prepare("
    SELECT id FROM family_memberships
    WHERE family_id = ? AND user_id = ?
");
$stmt->execute([$invite['family_id'], $user['id']]);

if ($stmt->fetch()) {
    response(false, "You are already a member of this family", null, 400);
}

$pdo->beginTransaction();

try {
    /* ---------------- 1️⃣ FAMILY MEMBERSHIP ---------------- */
    $stmt = $pdo->prepare("
        INSERT INTO family_memberships (family_id, user_id, role, status)
        VALUES (?, ?, ?, 'active')
    ");
    $stmt->execute([
        $invite['family_id'],
        $user['id'],
        $invite['role']
    ]);

    /* ---------------- 2️⃣ FIND OR CREATE GLOBAL MEMBER ---------------- */
    $stmt = $pdo->prepare("
        SELECT id FROM family_members
        WHERE user_id = ? AND iddelete = 0
        LIMIT 1
    ");
    $stmt->execute([$user['id']]);
    $memberId = $stmt->fetchColumn();

    if (!$memberId) {
        // Create ONE global member
        $stmt = $pdo->prepare("
            INSERT INTO family_members (first_name, last_name, user_id)
            VALUES (?, ?, ?)
        ");
        $stmt->execute([
            $user['first_name'] ?? 'Member',
            $user['last_name'] ?? '',
            $user['id']
        ]);
        $memberId = $pdo->lastInsertId();
    }

    /* ---------------- 3️⃣ LINK MEMBER TO FAMILY ---------------- */
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO user_member_links (user_id, family_id, member_id)
        VALUES (?, ?, ?)
    ");
    $stmt->execute([
        $user['id'],
        $invite['family_id'],
        $memberId
    ]);

    /* ---------------- 4️⃣ MARK NOTIFICATION READ ---------------- */
    $stmt = $pdo->prepare("
        UPDATE notifications
        SET is_read = 1
        WHERE user_id = ? AND reference_token = ?
    ");
    $stmt->execute([$user['id'], $token]);

    $pdo->commit();

    /* ---------------- 5️⃣ SEND PUSH TO INVITER ---------------- */
    $stmt = $pdo->prepare("
        SELECT id, first_name, fcm_token
        FROM users
        WHERE id = ?
    ");
    $stmt->execute([$invite['created_by']]);
    $inviter = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($inviter && !empty($inviter['fcm_token'])) {
        $name = $user['first_name'] ?? 'Someone';

        sendPushNotification(
            $inviter['fcm_token'],
            "Invitation accepted",
            "$name accepted your family invitation",
            [
                "type" => "invite_accepted",
                "family_id" => (string)$invite['family_id']
            ]
        );
    }

    response(true, "Successfully joined the family", [
        "family_id" => (int)$invite['family_id'],
        "member_id" => (int)$memberId
    ]);

} catch (Throwable $e) {
    $pdo->rollBack();
    response(false, "Failed to accept invite", [
        "error" => $e->getMessage()
    ], 500);
}
