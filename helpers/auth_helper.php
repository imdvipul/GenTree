<?php
// require_once __DIR__ . "/jwt_helper.php";
$jwtHelper = __DIR__ . "/jwt_helper.php";
if (!file_exists($jwtHelper)) {
    response(false, "JWT helper missing", null, 500);
    exit;
}
require_once $jwtHelper;

require_once __DIR__ . "/response.php";
require_once __DIR__ . "/../config/database.php";

function getAuthUser()
{
    $authHeader = null;

    // 1️⃣ Standard header
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    }
    // 2️⃣ FastCGI / Apache fallback
    elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    // 3️⃣ getallheaders fallback (case-insensitive for proxies/HTTP2)
    elseif (function_exists('getallheaders')) {
        $headers = array_change_key_case(getallheaders(), CASE_LOWER);
        if (isset($headers['authorization'])) {
            $authHeader = $headers['authorization'];
        }
    }

    if (!$authHeader) {
        response(false, "Authorization token missing", null, 401);
    }

    $token = str_replace("Bearer ", "", $authHeader);

    $payload = verifyJWT($token);
    if (!$payload || !isset($payload['user_id'])) {
        response(false, "Invalid or expired token", null, 401);
    }

    global $pdo;

    $stmt = $pdo->prepare("
        SELECT id, first_name, last_name, email, role, family_id, society_id, building, wing, floor, unit_number
        FROM users
        WHERE id = ? AND isdelete = 0
        LIMIT 1
    ");
    $stmt->execute([$payload['user_id']]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        response(false, "User not found", null, 401);
    }

    return [
        'id'          => (int)$user['id'],
        'first_name'  => $user['first_name'],
        'last_name'   => $user['last_name'],
        'email'       => $user['email'],
        'family_id'   => $user['family_id'],
        'role'        => $user['role'],
        'society_id'  => $user['society_id'] !== null ? (int)$user['society_id'] : null,
        'building'    => $user['building'],
        'wing'        => $user['wing'],
        'floor'       => $user['floor'],
        'unit_number' => $user['unit_number'],
    ];
}

/**
 * Returns optimal password hashing algorithm + options (Argon2id when available).
 */
function passwordHashSpec(): array {
    if (defined('PASSWORD_ARGON2ID')) {
        return [
            'algo'    => PASSWORD_ARGON2ID,
            'options' => [
                'memory_cost' => 65536, // 64 MiB (safe for t3.micro 916MB RAM)
                'time_cost'   => 3,
                'threads'     => 1,
            ],
        ];
    }

    return [
        'algo'    => PASSWORD_BCRYPT,
        'options' => ['cost' => 11],
    ];
}

/**
 * Hashes a password with Argon2id (or secure fallback).
 */
function hashPasswordSecure(string $plainPassword): string {
    $spec = passwordHashSpec();
    return password_hash($plainPassword, $spec['algo'], $spec['options']);
}

/**
 * Upgrades legacy bcrypt hashes to Argon2id transparently upon successful login.
 */
function upgradePasswordHashIfNeeded(PDO $pdo, int $userId, string $plainPassword, string $storedHash): void {
    if ($userId <= 0 || $plainPassword === '' || $storedHash === '') {
        return;
    }

    $spec = passwordHashSpec();
    if (!password_needs_rehash($storedHash, $spec['algo'], $spec['options'])) {
        return;
    }

    try {
        $newHash = password_hash($plainPassword, $spec['algo'], $spec['options']);
        $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ? LIMIT 1");
        $stmt->execute([$newHash, $userId]);
    } catch (Throwable $e) {
        error_log("[Auth] Password rehash skipped for user {$userId}: " . $e->getMessage());
    }
}








// require_once __DIR__ . "/jwt_helper.php";
// require_once __DIR__ . "/response.php";
// require_once __DIR__ . "/../config/database.php";

// function getAuthUser()
// {
//     $headers = [];

//     if (function_exists('getallheaders')) {
//         $headers = getallheaders();
//     }

//     if (!isset($headers['Authorization'])) {
//         if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
//             $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
//         } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
//             $headers['Authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
//         }
//     }

//     if (!isset($headers['Authorization'])) {
//         response(false, "Authorization token missing", null, 401);
//     }

//     $token = str_replace("Bearer ", "", $headers['Authorization']);

//     try {
//         $payload = verifyJWT($token);
//     } catch (Exception $e) {
//         response(false, "Invalid or expired token", null, 401);
//     }

//     // 🔹 Load full user from DB
//     global $pdo;

//     $stmt = $pdo->prepare("
//         SELECT 
//             id,
//             first_name,
//             last_name,
//             email,
//             role,
//             family_id
//         FROM users
//         WHERE id = ? AND isdelete = 0
//         LIMIT 1
//     ");

//     $stmt->execute([$payload['user_id']]);
//     $user = $stmt->fetch(PDO::FETCH_ASSOC);

//     if (!$user) {
//         response(false, "User not found", null, 401);
//     }

//     return [
//         'id'         => (int)$user['id'],
//         'first_name' => $user['first_name'],
//         'last_name'  => $user['last_name'],
//         'email'      => $user['email'],
//         'family_id'  => $user['family_id'],
//         'role'       => $user['role'],
//     ];
// }



