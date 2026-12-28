<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

$user = getAuthUser();
enforceRateLimit($pdo, 'events_upload_image', 20, 60, (int)$user['id']);

$eventId = (int)($_POST['event_id'] ?? 0);

if (!$eventId || !isset($_FILES['image'])) {
    response(false, "Event ID and image required", null, 400);
}

if (!canManageEvent($pdo, (int)$user['id'], $eventId)) {
    response(false, "You are not allowed to upload an image for this event", null, 403);
}

$file = $_FILES['image'];
$validated = validateSafeUpload(
    $file,
    [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
    ],
    5 * 1024 * 1024
);
$ext = $validated['ext'];

/* Upload directory */
$dir = __DIR__ . "/../../public/uploads/events/";
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

$filename = "event_" . uniqid() . "." . $ext;
$path = $dir . $filename;

if (!move_uploaded_file($file['tmp_name'], $path)) {
    response(false, "Image upload failed", null, 500);
}

$imagePath = "uploads/events/" . $filename;

/* Save image path */
$stmt = $pdo->prepare("
    UPDATE life_events
    SET cover_image = ?
    WHERE id = ?
");
$stmt->execute([$imagePath, $eventId]);

response(true, "Event image uploaded successfully", [
    "image" => $imagePath
]);
