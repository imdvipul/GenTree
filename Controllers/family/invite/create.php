<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../../config/database.php";
require_once __DIR__ . "/../../../helpers/response.php";
require_once __DIR__ . "/../../../helpers/auth_helper.php";
require_once __DIR__ . "/../../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../../helpers/rate_limit_helper.php";

$user = getAuthUser();
enforceRateLimit($pdo, 'family_invite_legacy', 20, 60, (int)$user['id']);

$familyId = (int)($_POST['family_id'] ?? 0);
if (!$familyId) {
    response(false, "family_id required", null, 400);
}

$callerRole = requireFamilyMembership($pdo, (int)$user['id'], $familyId, ['owner', 'editor']);
$role = strtolower(trim((string)($_POST['role'] ?? 'viewer')));
if (!in_array($role, ['viewer', 'editor', 'member'], true)) {
    response(false, "Invalid role", null, 400);
}

$token = bin2hex(random_bytes(24));

$stmt = $pdo->prepare("
INSERT INTO family_invites (family_id, token, role, created_by)
VALUES (?, ?, ?, ?)
");

$stmt->execute([
  $familyId,
  $token,
  $role,
  $user['id']
]);

response(true, "Invite created", [
  "invite_url" => "https://gentreeweb.amplify.app/join/$token",
  "token" => $token
]);
