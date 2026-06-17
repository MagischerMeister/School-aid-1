<?php
declare(strict_types=1);

require_once __DIR__ . '/../alarm.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
    exit;
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$username = trim((string)($input['username'] ?? ''));
$password = (string)($input['password'] ?? '');
$deviceToken = trim((string)($input['device_token'] ?? ''));
$deviceName = trim((string)($input['device_name'] ?? 'Android'));

if ($username === '' || $password === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'missing_credentials']);
    exit;
}

$user = db_query($pdo, 'SELECT * FROM users WHERE username = ?', [$username])[0] ?? null;

if (!$user || !verify_password($password, (string)$user['password'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'invalid_credentials']);
    exit;
}

$apiToken = create_mobile_session($pdo, (int)$user['id']);

if ($deviceToken !== '') {
    upsert_mobile_device_token($pdo, (int)$user['id'], $deviceToken, substr($deviceName, 0, 255));
}

echo json_encode([
    'success' => true,
    'token' => $apiToken,
    'user' => [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'name' => $user['name'] ?? $user['username'],
        'role' => (int)($user['role'] ?? 0),
    ],
], JSON_UNESCAPED_UNICODE);
