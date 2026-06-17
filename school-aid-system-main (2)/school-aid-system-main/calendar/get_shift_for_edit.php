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

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    echo json_encode(['error' => 'Ungültige Schicht-ID']);
    exit;
}

try {
    $sql = "SELECT id, start_time, end_time, 
                   leader_id, backpack_id, protocol_id, medics,
                   b_leader_id, b_backpack_id, b_protocol_id, b_medics
            FROM shifts WHERE id = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id]);
    $shift = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$shift) {
        echo json_encode(['error' => 'Schicht nicht gefunden']);
        exit;
    }

    // JSON-Felder in Arrays konvertieren (falls NULL oder leere Strings -> leeres Array)s
    $shift['medics'] = json_decode($shift['medics'], true) ?: [];
    $shift['b_medics'] = json_decode($shift['b_medics'], true) ?: [];

    // Sicherstellen, dass alle IDs als Integer zurückkommen (für selects)
    foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
        $shift[$field] = $shift[$field] ? (int)$shift[$field] : null;
    }

    echo json_encode(['success' => true, 'data' => $shift]);
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage()]);
}