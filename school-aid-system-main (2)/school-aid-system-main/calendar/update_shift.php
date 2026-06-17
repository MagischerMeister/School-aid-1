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

// Nur POST erlaubens
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Ungültige Anfrage.']);
    exit;
}

$shiftId = filter_input(INPUT_POST, 'shift_id', FILTER_VALIDATE_INT);
if (!$shiftId) {
    echo json_encode(['success' => false, 'error' => 'Schicht-ID fehlt.']);
    exit;
}

$currentStmt = $pdo->prepare("SELECT id, start_time, end_time FROM shifts WHERE id = ?");
$currentStmt->execute([$shiftId]);
$currentShift = $currentStmt->fetch(PDO::FETCH_ASSOC);

if (!$currentShift) {
    echo json_encode(['success' => false, 'error' => 'Schicht nicht gefunden.']);
    exit;
}

// Hilfsfunktion: leere Strings/Dropdown-"None" in NULL umwandeln
function nullIfEmpty($value) {
    return ($value === '' || $value === null) ? null : (int)$value;
}

$leader_id    = nullIfEmpty($_POST['leader_id'] ?? null);
$backpack_id  = nullIfEmpty($_POST['backpack_id'] ?? null);
$protocol_id  = nullIfEmpty($_POST['protocol_id'] ?? null);
$b_leader_id  = nullIfEmpty($_POST['b_leader_id'] ?? null);
$b_backpack_id = nullIfEmpty($_POST['b_backpack_id'] ?? null);
$b_protocol_id = nullIfEmpty($_POST['b_protocol_id'] ?? null);

$startFormatted = calendar_datetime_for_db($_POST['start_time'] ?? $currentShift['start_time']);
$endFormatted = calendar_datetime_for_db($_POST['end_time'] ?? $currentShift['end_time']);

if ($startFormatted === null || $endFormatted === null) {
    echo json_encode(['success' => false, 'error' => 'Start und Ende sind erforderlich.']);
    exit;
}

if (strtotime($startFormatted) >= strtotime($endFormatted)) {
    echo json_encode(['success' => false, 'error' => 'Das Ende muss nach dem Start liegen.']);
    exit;
}

// Medics-Arrays aus JSON-String dekodieren und bereinigen
$medicsRaw = $_POST['medics'] ?? '[]';
$medics = calendar_normalise_user_ids($medicsRaw);
$medicsJson = json_encode($medics);

$bMedicsRaw = $_POST['b_medics'] ?? '[]';
$bMedics = calendar_normalise_user_ids($bMedicsRaw);
$bMedicsJson = json_encode($bMedics);

$assignment = [
    'leader_id' => $leader_id,
    'backpack_id' => $backpack_id,
    'protocol_id' => $protocol_id,
    'medics' => $medics,
    'b_leader_id' => $b_leader_id,
    'b_backpack_id' => $b_backpack_id,
    'b_protocol_id' => $b_protocol_id,
    'b_medics' => $bMedics,
];

if (!empty(calendar_duplicate_assignment_ids($assignment))) {
    echo json_encode(['success' => false, 'error' => 'Jede Person kann pro Schicht nur einmal zugewiesen werden.']);
    exit;
}

$assignedUserIds = calendar_assignment_user_ids($assignment);
$conflicts = !empty($assignedUserIds)
    ? calendar_absence_overlaps($pdo, $startFormatted, $endFormatted, $assignedUserIds)
    : [];
if (!empty($conflicts)) {
    echo json_encode(['success' => false, 'error' => calendar_absence_conflict_message($conflicts)]);
    exit;
}

try {
    $sql = "UPDATE shifts SET 
                start_time = ?,
                end_time = ?,
                leader_id = ?,
                backpack_id = ?,
                protocol_id = ?,
                medics = ?,
                b_leader_id = ?,
                b_backpack_id = ?,
                b_protocol_id = ?,
                b_medics = ?
            WHERE id = ?";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        $startFormatted,
        $endFormatted,
        $leader_id,
        $backpack_id,
        $protocol_id,
        $medicsJson,
        $b_leader_id,
        $b_backpack_id,
        $b_protocol_id,
        $bMedicsJson,
        $shiftId
    ]);

    echo json_encode([
        'success' => true,
        'data' => [
            'id' => $shiftId,
            'start_time' => $startFormatted,
            'end_time' => $endFormatted,
        ],
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
