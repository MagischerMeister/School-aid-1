<?php
include "../php/core/core.php";
if(!is_logged_in()){
    exit();
}
if($_SESSION['role'] != 2){
    exit();
}
?>
<?php
header('Content-Type: application/json');
error_reporting(0);
ini_set('display_errors', 0);

require_once __DIR__ . '/../php/core/db_connection.php';
require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/shift_availability.php';

$tagId = filter_input(INPUT_GET, 'tag_id', FILTER_VALIDATE_INT);
if (!$tagId) {
    echo json_encode(['success' => false, 'error' => 'Qualifikation fehlt oder ist ungültig.']);
    exit;
}

try {
    $startTime = calendar_datetime_for_db($_GET['start_time'] ?? null);
    $endTime = calendar_datetime_for_db($_GET['end_time'] ?? null);
    $unavailableByUser = [];

    if ($startTime !== null && $endTime !== null && strtotime($startTime) < strtotime($endTime)) {
        foreach (calendar_absence_overlaps($pdo, $startTime, $endTime) as $absence) {
            $unavailableByUser[(int) $absence['user_id']] = $absence;
        }
    }

    // Entferne die eckigen Klammern und suche mit FIND_IN_SETs
    $sql = "SELECT id, name 
            FROM users 
            WHERE tags IS NOT NULL 
              AND FIND_IN_SET(?, REPLACE(REPLACE(tags, '[', ''), ']', '')) > 0
            ORDER BY name";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tagId]);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($users as &$user) {
        $userId = (int) $user['id'];
        $absence = $unavailableByUser[$userId] ?? null;

        $user['id'] = $userId;
        $user['unavailable'] = $absence !== null;
        $user['absence_start'] = $absence['starts_at'] ?? null;
        $user['absence_end'] = $absence['ends_at'] ?? null;
    }
    unset($user);
    
    echo json_encode(['success' => true, 'users' => $users]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
