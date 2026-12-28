<?php

require_once __DIR__ . "/response.php";

/**
 * Extracts client IP safely, preferring leftmost forwarded IP when behind reverse proxies / CloudFront.
 */
function getClientIpAddress(): string {
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ];

    foreach ($candidates as $raw) {
        if (!$raw) continue;
        $first = trim(explode(',', (string)$raw)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }

    return '0.0.0.0';
}

/**
 * Lightweight MySQL-backed fixed-window rate limiter.
 * Returns HTTP 429 with Retry-After header when exceeded.
 * Fails open gracefully if rate-limit storage isn't initialized or errors occur.
 */
function enforceRateLimit(
    PDO $pdo,
    string $bucket,
    int $maxRequests,
    int $windowSeconds,
    ?int $userId = null,
    string $extraIdentifier = ''
): void {
    $ip = getClientIpAddress();
    // Skip local loopback health/cron automation calls
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return;
    }

    $identity = ($userId !== null && $userId > 0)
        ? ('u:' . $userId)
        : ('ip:' . $ip);

    if ($extraIdentifier !== '') {
        $identity .= ':' . strtolower(trim($extraIdentifier));
    }

    $scopeKey = substr(hash('sha256', $bucket . '|' . $identity), 0, 64);
    $now = time();
    $windowStart = (int)(floor($now / max(1, $windowSeconds)) * max(1, $windowSeconds));
    $retryAfter = max(1, ($windowStart + $windowSeconds) - $now);

    try {
        // Probabilistic cleanup of expired windows (1% of requests)
        if (random_int(1, 100) === 1) {
            $cutoff = $now - max($windowSeconds * 4, 3600);
            $pdo->prepare("DELETE FROM api_rate_limits WHERE window_start < ?")
                ->execute([$cutoff]);
        }

        $stmt = $pdo->prepare("
            INSERT INTO api_rate_limits (scope_key, window_start, request_count)
            VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE
                request_count = IF(window_start = VALUES(window_start), request_count + 1, 1),
                window_start  = VALUES(window_start)
        ");
        $stmt->execute([$scopeKey, $windowStart]);

        $sel = $pdo->prepare("
            SELECT request_count
            FROM api_rate_limits
            WHERE scope_key = ? AND window_start = ?
            LIMIT 1
        ");
        $sel->execute([$scopeKey, $windowStart]);
        $count = (int)$sel->fetchColumn();

        header("X-RateLimit-Limit: " . $maxRequests);
        header("X-RateLimit-Remaining: " . max(0, $maxRequests - $count));

        if ($count > $maxRequests) {
            header("Retry-After: " . $retryAfter);
            response(
                false,
                "Too many requests. Please wait {$retryAfter} seconds and try again.",
                ['retry_after' => $retryAfter],
                429
            );
        }
    } catch (Throwable $e) {
        // Never break production API if rate limit table isn't migrated yet
        error_log("[RateLimit] Skipped check: " . $e->getMessage());
    }
}
