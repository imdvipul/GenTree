<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/jwt_helper.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

// Secure user auth
$user = getAuthUser();
enforceRateLimit($pdo, 'documents_upload', 20, 60, (int)$user['id']);

if (!isset($_FILES['document'])) {
    response(false, "No document file uploaded");
}

$file = $_FILES['document'];
$validated = validateSafeUpload(
    $file,
    [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
    ],
    10 * 1024 * 1024
);
$ext = $validated['ext'];

$dir = __DIR__ . "/../../public/uploads/documents/";

if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

// Generate secure unique filename
$filename = uniqid("doc_") . "_" . time() . "." . strtolower($ext);
$path = $dir . $filename;

if (!move_uploaded_file($file['tmp_name'], $path)) {
    response(false, "Failed to write document file to server disk");
}

$relativeUrl = "uploads/documents/" . $filename;

response(true, "Document uploaded successfully", [
    "file_path" => $relativeUrl,
    "mime_type" => $validated['mime'],
    "original_name" => $file['name']
]);
