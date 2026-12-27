<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/response.php";

$user = getAuthUser();
$userId = $user['id'];

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data) || !array_key_exists('fcm_token', $data)) {
    response(false, "fcm_token field required");
}

$rawToken = trim((string)($data['fcm_token'] ?? ''));
$token = $rawToken !== '' ? $rawToken : null;

$stmt = $pdo->prepare("UPDATE users SET fcm_token = ? WHERE id = ?");
$stmt->execute([$token, $userId]);

response(true, $token ? "Token saved" : "Token cleared");
