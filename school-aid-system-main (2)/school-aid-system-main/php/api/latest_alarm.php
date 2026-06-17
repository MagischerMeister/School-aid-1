<?php
declare(strict_types=1);

require_once __DIR__ . '/../alarm.php';

header('Content-Type: application/json; charset=utf-8');

$user = mobile_user_from_bearer($pdo);
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'not_authenticated']);
    exit;
}

echo json_encode([
    'success' => true,
    'alarm' => get_active_alarm($pdo),
], JSON_UNESCAPED_UNICODE);
