<?php
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../helpers/response.php";
require_once __DIR__ . "/../../helpers/rate_limit_helper.php";

$input = json_decode(file_get_contents("php://input"), true);
$email = trim($input['email'] ?? '');

if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    response(false, "Valid email required", null, 400);
}

enforceRateLimit($pdo, 'auth_email_otp_send', 3, 300, null, strtolower($email));

// Cryptographically secure OTP
$otp = random_int(100000, 999999);
$expires = date("Y-m-d H:i:s", strtotime("+5 minutes"));

// Delete old OTP
$pdo->prepare("DELETE FROM email_otps WHERE email = ?")->execute([$email]);

// Save OTP
$stmt = $pdo->prepare("INSERT INTO email_otps (email, otp, expires_at) VALUES (?, ?, ?)");
$stmt->execute([$email, $otp, $expires]);

// Send mail
$subject = "Your OTP Code";
$message = "Your OTP is: $otp\nValid for 5 minutes.";
$headers = "From: GenTree pakusbot@gmail.com";

mail($email, $subject, $message, $headers);

response(true, "OTP sent");
