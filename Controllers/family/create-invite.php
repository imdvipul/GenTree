<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

require_once __DIR__ . "/../../models/User.php";
require_once __DIR__ . "/../../models/Notification.php";

$user = getAuthUser();

if (!$user || !$user['id']) {
    response(false, "Unauthorized", null, 401);
}

enforceRateLimit($pdo, 'family_create_invite', 20, 60, (int)$user['id']);

$input = json_decode(file_get_contents("php://input"), true);
$targetFamilyId = (int)($input['family_id'] ?? $user['family_id'] ?? 0);

if (!$targetFamilyId) {
    response(false, "You are not part of any family", null, 400);
}

$callerRole = requireFamilyMembership(
    $pdo,
    (int)$user['id'],
    $targetFamilyId,
    ['owner', 'editor'],
    "You do not have permission to invite members"
);

$role = $input['role'] ?? 'viewer';
$email = trim($input['email'] ?? '');

if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    response(false, "Valid invite email is required", null, 400);
}

$allowedRoles = ['viewer', 'member', 'editor', 'admin', 'owner'];
if (!in_array($role, $allowedRoles, true)) {
    response(false, "Invalid role", null, 400);
}
if (in_array($role, ['admin', 'owner'], true) && !in_array($callerRole, ['owner', 'admin'], true)) {
    response(false, "Only a family owner can invite admins or owners", null, 403);
}

// Generate token
$token = bin2hex(random_bytes(24));
$expiresAt = date("Y-m-d H:i:s", strtotime("+7 days"));

// Save invite
$stmt = $pdo->prepare("
    INSERT INTO family_invites (family_id, token, role, created_by, expires_at)
    VALUES (?, ?, ?, ?, ?)
");

$stmt->execute([
    $targetFamilyId,
    $token,
    $role,
    $user['id'],
    $expiresAt
]);

// 🔔 NOTIFICATION LOGIC
$userModel = new User($pdo);
$notificationModel = new Notification($pdo);

// check if user already exists
$invitedUser = $userModel->findByEmail($email);

if ($invitedUser) {
    $notificationModel->create(
        $invitedUser['id'],
        "Family Invitation",
        "You have been invited to join a family. Open the app to accept.",
        "family_invite",
        $token
    );
}

$inviteUrl = "https://yourapp.com/join/$token";

response(true, "Invite created successfully", [
    "token" => $token,
    "invite_url" => $inviteUrl,
    "expires_at" => $expiresAt
]);
