<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';

header('Content-Type: application/json; charset=UTF-8');
error_reporting(0);
ini_set('display_errors', '0');

if (!is_logged_in() || (int)($_SESSION['role'] ?? 0) !== 2) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Keine Berechtigung.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Ungueltige Anfrage.']);
    exit;
}

$shiftId = filter_input(INPUT_POST, 'shift_id', FILTER_VALIDATE_INT);
if (!$shiftId) {
    echo json_encode(['success' => false, 'error' => 'Schicht-ID fehlt.']);
    exit;
}

try {
    $shift = db_query($pdo, 'SELECT id FROM shifts WHERE id = :id LIMIT 1', ['id' => $shiftId])[0] ?? null;
    if ($shift === null) {
        echo json_encode(['success' => false, 'error' => 'Schicht nicht gefunden.']);
        exit;
    }

    $pdo->beginTransaction();
    db_query($pdo, 'UPDATE alarm SET shift_id = NULL WHERE shift_id = :id', ['id' => $shiftId]);
    db_query($pdo, 'DELETE FROM shifts WHERE id = :id', ['id' => $shiftId]);
    $pdo->commit();

    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
