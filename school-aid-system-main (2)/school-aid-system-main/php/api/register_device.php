<?php
declare(strict_types=1);

require_once __DIR__ . '/../alarm.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

$user = mobile_user_from_bearer($pdo);
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'not_authenticated']);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$deviceToken = trim((string)($input['device_token'] ?? ''));
$deviceName = trim((string)($input['device_name'] ?? 'Android'));

if ($deviceToken === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'missing_device_token']);
    exit;
}

upsert_mobile_device_token($pdo, (int)$user['id'], $deviceToken, substr($deviceName, 0, 255));

echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
