<?php
header("Content-Type: application/json");

require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/auth_helper.php";
require_once __DIR__ . "/../../helpers/rbac_helper.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

$user = getAuthUser();
enforceRateLimit($pdo, 'members_upload_avatar', 20, 60, (int)$user['id']);

$memberId = (int)($_POST['member_id'] ?? 0);

if (!$memberId || !isset($_FILES['image'])) {
    response(false, "Member ID and image required", null, 400);
}

/* Check member belongs to a family where caller is owner/editor or creator */
requireMemberAccess(
    $pdo,
    (int)$user['id'],
    $memberId,
    ['owner', 'editor'],
    "Unauthorized member access"
);

$stmt = $pdo->prepare("
    SELECT avatar_url
    FROM family_members
    WHERE id = ? AND iddelete = 0
    LIMIT 1
");
$stmt->execute([$memberId]);
$member = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$member) {
    response(false, "Member not found", null, 404);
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
    2 * 1024 * 1024
);
$ext = $validated['ext'];

/* Upload directory */
$dir = __DIR__ . "/../../public/uploads/family/members/";
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}

/* Delete old avatar */
if (!empty($member['avatar_url'])) {
    $oldPath = __DIR__ . "/../../public/" . $member['avatar_url'];
    if (file_exists($oldPath)) {
        unlink($oldPath);
    }
}

$filename = "member_" . $memberId . "_" . uniqid() . "." . $ext;
$path = $dir . $filename;

if (!move_uploaded_file($file['tmp_name'], $path)) {
    response(false, "Image upload failed", null, 500);
}

$imagePath = "uploads/family/members/" . $filename;

/* Save avatar */
$stmt = $pdo->prepare("
    UPDATE family_members
    SET avatar_url = ?
    WHERE id = ?
");
$stmt->execute([$imagePath, $memberId]);

response(true, "Avatar uploaded successfully", [
    "avatar" => $imagePath
]);
