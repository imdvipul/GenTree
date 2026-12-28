<?php

function response(bool $status, string $message, $data = null, int $httpCode = 200) {
    if ($httpCode !== 200) {
        http_response_code($httpCode);
    }
    echo json_encode([
        "status" => $status,
        "message" => $message,
        "data" => $data
    ]);
    exit;
}
