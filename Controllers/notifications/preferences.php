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

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents("php://input"), true) ?? [];
        $updated = upsertUserNotificationPreferences($pdo, $userId, $input);
        response(true, "Notification preferences updated", $updated);
    }

    $prefs = getUserNotificationPreferences($pdo, $userId);
    response(true, "Notification preferences loaded", $prefs);
} catch (Throwable $e) {
    error_log("[notifications/preferences Error] " . $e->getMessage());
    response(false, "Failed to handle notification preferences", ["error" => $e->getMessage()], 500);
}
