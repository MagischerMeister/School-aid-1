<?php
declare(strict_types=1);

require_once __DIR__ . '/../alarm.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'method_not_allowed']);
        exit;
    }

    $user = mobile_user_from_request($pdo);
    if (!$user) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'not_authenticated']);
        exit;
    }

    $raw = (string)file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        parse_str($raw, $input);
    }
    if (!is_array($input) || empty($input)) {
        $input = $_POST;
    }

    $alarmId = (int)($input['alarm_id'] ?? 0);
    $alarm = $alarmId > 0 ? get_active_alarm_by_id($pdo, $alarmId) : get_active_alarm($pdo);

    if (!$alarm) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'alarm_not_found']);
        exit;
    }

    record_alarm_user_response($pdo, $alarm, (int)$user['id'], 'acknowledged');

    echo json_encode([
        'success' => true,
        'alarm_id' => (int)$alarm['id'],
        'user_id' => (int)$user['id'],
        'status' => 'acknowledged',
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'server_error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
