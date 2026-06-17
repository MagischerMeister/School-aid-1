<?php
include "../php/core/core.php";
if(!is_logged_in()){
    exit();
}

?>
<?php
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

require_once __DIR__ . '/../php/core/db_connection.php';
require_once __DIR__ . '/../php/core/core.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    echo json_encode(['error' => 'Ungültige Schicht-ID']);
    exit;
}

try {
    $sql = "SELECT id, start_time, end_time, leader_id, backpack_id, protocol_id, medics,
                   b_leader_id, b_protocol_id, b_backpack_id, b_medics
            FROM shifts WHERE id = ?";
    $result = db_query($pdo, $sql, [$id]);

    if (empty($result)) {
        echo json_encode(['error' => 'Schicht nicht gefunden']);
        exit;
    }

    $shift = $result[0];

    // Alle User-IDs sammeln
    $userIds = [];

    foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_protocol_id', 'b_backpack_id'] as $field) {
        if (!empty($shift[$field])) {
            $userIds[] = (int)$shift[$field];
        }
    }

    // Medics aus JSON parsen (immer als Array sicherstellen)s
    $medicsIds = json_decode($shift['medics'], true);
    if (!is_array($medicsIds)) $medicsIds = [];
    $bMedicsIds = json_decode($shift['b_medics'], true);
    if (!is_array($bMedicsIds)) $bMedicsIds = [];

    foreach (array_merge($medicsIds, $bMedicsIds) as $uid) {
        if (!empty($uid)) {
            $userIds[] = (int)$uid;
        }
    }

    // Eindeutige IDs, neu indiziert
    $uniqueIds = array_values(array_unique($userIds));

    // User-Namen abfragen
    $userNames = [];
    if (!empty($uniqueIds)) {
        $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
        $stmt = $pdo->prepare("SELECT id, name FROM users WHERE id IN ($placeholders)");
        $stmt->execute($uniqueIds);  // $uniqueIds ist jetzt garantiert 0..n indiziert
        $users = $stmt->fetchAll();
        foreach ($users as $user) {
            $userNames[$user['id']] = $user['name'];
        }
    }

    // Einzelfelder ersetzen
    foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_protocol_id', 'b_backpack_id'] as $field) {
        $idVal = $shift[$field];
        $shift[$field] = $userNames[$idVal] ?? '—';
    }

    // Anzeige-Strings für Medics
    $medicsNames = array_map(fn($uid) => $userNames[$uid] ?? $uid, $medicsIds);
    $shift['medics_display'] = !empty($medicsNames) ? implode(', ', $medicsNames) : '—';

    $bMedicsNames = array_map(fn($uid) => $userNames[$uid] ?? $uid, $bMedicsIds);
    $shift['b_medics_display'] = !empty($bMedicsNames) ? implode(', ', $bMedicsNames) : '—';

    // Ursprüngliche JSON-Felder entfernen (optional)
    unset($shift['medics'], $shift['b_medics']);

    echo json_encode(['success' => true, 'data' => $shift]);

} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage()]);
}