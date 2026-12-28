<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

$input = json_decode(file_get_contents("php://input"), true);

$email = trim($input['email'] ?? '');
$otp = trim($input['otp'] ?? '');

if (!$email || !$otp) response(false, "Missing data", null, 400);

enforceRateLimit($pdo, 'auth_email_otp_verify', 8, 300, null, strtolower($email));

$stmt = $pdo->prepare("SELECT * FROM email_otps WHERE email = ? AND otp = ? AND expires_at > NOW()");
$stmt->execute([$email, $otp]);
$valid = $stmt->fetch();

if (!$valid) {
    response(false, "Invalid or expired OTP");
}

// Delete OTP after use
$pdo->prepare("DELETE FROM email_otps WHERE email = ?")->execute([$email]);

response(true, "OTP verified");
