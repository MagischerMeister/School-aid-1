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

    // Accept JSON body or form data
    $raw = (string)file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        parse_str($raw, $input);
    }
    if (!is_array($input) || empty($input)) {
        $input = $_POST;
    }

    $alarmId = (int)($input['alarm_id'] ?? 0);
    $declinedUser = mobile_user_from_request($pdo);
    $declinedUserId = $declinedUser ? (int)$declinedUser['id'] : null;

    // Fallback: try latest alarm if no id given
    if ($alarmId <= 0) {
        $latest = get_active_alarm($pdo);
        if ($latest) {
            $alarmId = (int)$latest['id'];
        }
    }

    if ($alarmId <= 0) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'missing_alarm_id',
            'received_body' => substr($raw, 0, 200),
        ]);
        exit;
    }

    $rows = db_query($pdo, 'SELECT * FROM alarm WHERE id = ? LIMIT 1', [$alarmId]);
    $alarm = $rows[0] ?? null;

    if (!$alarm) {
        // Try latest as fallback
        $alarm = db_query($pdo, 'SELECT * FROM alarm ORDER BY id DESC LIMIT 1')[0] ?? null;
    }

    if (!$alarm) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'alarm_not_found']);
        exit;
    }

    $normalised = normalise_alarm_row($alarm);
    $result = notify_backup_users_for_alarm($pdo, $normalised, $declinedUserId);

    echo json_encode([
        'success' => true,
        'alarm_id_used' => (int)$alarm['id'],
        'declined_user_id' => $declinedUserId,
        'forwarded_to_backup' => $result,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'server_error',
        'message' => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
