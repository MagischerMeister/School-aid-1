<?php
header('Content-Type: text/html; charset=UTF-8');
date_default_timezone_set('Europe/Berlin');

include "core/core.php";
include "core/db_connection.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole = (int)($_SESSION['role'] ?? 0);

if ($currentRole < 1) {
    http_response_code(403);
    echo "Diese Seite ist nur für Sanitäter verfügbar.";
    exit();
}

$slotConfig = [
    'leader' => ['active' => 'leader_id', 'backup' => 'b_leader_id', 'tag' => 5, 'label' => 'Einsatzleiter'],
    'backpack' => ['active' => 'backpack_id', 'backup' => 'b_backpack_id', 'tag' => 4, 'label' => 'Rucksackträger'],
    'protocol' => ['active' => 'protocol_id', 'backup' => 'b_protocol_id', 'tag' => 3, 'label' => 'Protokoll'],
];

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function normalise_ids($value): array {
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        $value = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($value)) return [];

    $ids = [];
    foreach ($value as $id) {
        if (is_numeric($id)) $ids[] = (int)$id;
    }
    return array_values(array_unique(array_filter($ids, fn($id) => $id > 0)));
}

function has_absences_table(PDO $pdo): bool {
    static $exists = null;
    if ($exists !== null) return $exists;

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'absences'");
        $exists = (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        $exists = false;
    }

    return $exists;
}

function decode_shift_snapshots($value): array {
    if (is_array($value)) return $value;
    if (!is_string($value) || trim($value) === '') return [];

    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
}

function normalise_absence_row(array $row): array {
    $startsAt = $row['starts_at'] ?? $row['start_date'] ?? '';
    $endsAt = $row['ends_at'] ?? $row['end_date'] ?? '';

    return [
        'id' => $row['id'] ?? null,
        'user_id' => (int)($row['user_id'] ?? 0),
        'start_date' => substr((string)$startsAt, 0, 10),
        'end_date' => substr((string)$endsAt, 0, 10),
        'reason' => (string)($row['reason'] ?? ''),
        'created_at' => (string)($row['created_at'] ?? ''),
        'shifts' => decode_shift_snapshots($row['shifts'] ?? []),
        'storage' => $row['storage'] ?? 'file',
    ];
}

function load_absences(PDO $pdo): array {
    if (!has_absences_table($pdo)) {
        return [];
    }

    $rows = db_query($pdo, "SELECT id, user_id, shifts, starts_at, ends_at, reason, created_at FROM absences ORDER BY created_at DESC", []);
    $absences = [];
    foreach ($rows as $row) {
        $row['storage'] = 'db';
        $absences[] = normalise_absence_row($row);
    }

    return $absences;
}

function insert_absence(PDO $pdo, array &$absences, array $absence): array {
    if (!has_absences_table($pdo)) {
        throw new Exception('Die Tabelle absences wurde nicht gefunden.');
    }

    db_query($pdo,
        "INSERT INTO absences (user_id, shifts, starts_at, ends_at, reason, created_at)
         VALUES (:user_id, :shifts, :starts_at, :ends_at, :reason, :created_at)",
        [
            'user_id' => $absence['user_id'],
            'shifts' => json_encode($absence['shifts'] ?? []),
            'starts_at' => $absence['start_date'] . ' 00:00:00',
            'ends_at' => $absence['end_date'] . ' 23:59:59',
            'reason' => $absence['reason'] ?? '',
            'created_at' => $absence['created_at'],
        ]
    );

    $absence['id'] = (int)$pdo->lastInsertId();
    $absence['storage'] = 'db';
    $absences[] = $absence;
    return $absence;
}

function delete_absence(PDO $pdo, array &$absences, array $absence): void {
    if (!has_absences_table($pdo)) {
        throw new Exception('Die Tabelle absences wurde nicht gefunden.');
    }

    db_query($pdo, "DELETE FROM absences WHERE id = :id AND user_id = :user_id", [
        'id' => $absence['id'],
        'user_id' => $absence['user_id'],
    ]);
    $absences = array_values(array_filter($absences, fn($row) => (int)$row['id'] !== (int)$absence['id']));
}

function absence_overlaps_range(array $absence, int $userId, string $startDate, string $endDate): bool {
    return (int)($absence['user_id'] ?? 0) === $userId
        && ($absence['start_date'] ?? '') <= $endDate
        && ($absence['end_date'] ?? '') >= $startDate;
}

function user_has_absence_overlap(array $absences, int $userId, string $startDate, string $endDate): bool {
    foreach ($absences as $absence) {
        if (absence_overlaps_range($absence, $userId, $startDate, $endDate)) return true;
    }
    return false;
}

function shift_day(array $shift): string {
    return date('Y-m-d', strtotime((string)$shift['start_time']));
}

function is_user_absent_for_shift(array $absences, int $userId, array $shift): bool {
    $day = shift_day($shift);
    foreach ($absences as $absence) {
        if ((int)$absence['user_id'] === $userId && $absence['start_date'] <= $day && $absence['end_date'] >= $day) {
            return true;
        }
    }
    return false;
}

function shift_assignment_snapshot(array $shift): array {
    return [
        'id' => (int)$shift['id'],
        'leader_id' => $shift['leader_id'] ?: null,
        'backpack_id' => $shift['backpack_id'] ?: null,
        'protocol_id' => $shift['protocol_id'] ?: null,
        'medics' => normalise_ids($shift['medics'] ?? []),
        'b_leader_id' => $shift['b_leader_id'] ?: null,
        'b_backpack_id' => $shift['b_backpack_id'] ?: null,
        'b_protocol_id' => $shift['b_protocol_id'] ?: null,
        'b_medics' => normalise_ids($shift['b_medics'] ?? []),
    ];
}

function shift_assigned_user_ids(array $shift): array {
    $ids = [];
    foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
        if (!empty($shift[$field])) $ids[] = (int)$shift[$field];
    }

    return array_values(array_unique(array_merge(
        $ids,
        normalise_ids($shift['medics'] ?? []),
        normalise_ids($shift['b_medics'] ?? [])
    )));
}

function get_user_gender(PDO $pdo, int $userId) {
    if ($userId <= 0) return null;

    $stmt = $pdo->prepare("SELECT gender FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? $row['gender'] : null;
}

function find_replacement(PDO $pdo, int $tagId, $gender, array $shift, array $absences, array $extraExclude = []): ?int {
    $exclude = array_values(array_unique(array_merge(shift_assigned_user_ids($shift), $extraExclude)));
    $sql = "SELECT id
            FROM users
            WHERE role = 1
              AND tags IS NOT NULL
              AND FIND_IN_SET(?, REPLACE(REPLACE(tags, '[', ''), ']', '')) > 0";
    $params = [$tagId];

    if ($gender === null || $gender === '') {
        $sql .= " AND gender IS NULL";
    } else {
        $sql .= " AND gender = ?";
        $params[] = $gender;
    }

    $sql .= " ORDER BY name, username";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $candidateId = (int)$row['id'];
        if (in_array($candidateId, $exclude, true)) continue;
        if (is_user_absent_for_shift($absences, $candidateId, $shift)) continue;
        return $candidateId;
    }

    return null;
}

function process_single_slot(PDO $pdo, array &$shift, array $slot, int $absentUserId, array $absences, array &$messages): bool {
    $activeField = $slot['active'];
    $backupField = $slot['backup'];
    $activeId = !empty($shift[$activeField]) ? (int)$shift[$activeField] : null;
    $backupId = !empty($shift[$backupField]) ? (int)$shift[$backupField] : null;

    if ($activeId === $absentUserId) {
        $shift[$activeField] = $backupId ?: null;
        $shift[$backupField] = null;

        if ($backupId) {
            $gender = get_user_gender($pdo, $backupId);
            $replacement = find_replacement($pdo, $slot['tag'], $gender, $shift, $absences, [$absentUserId, $backupId]);
            $shift[$backupField] = $replacement;
            $messages[] = $slot['label'] . ': Backup #' . $backupId . ' ist aktiv nachgerückt.';
            $messages[] = $replacement
                ? $slot['label'] . ': Neuer Backup #' . $replacement . ' wurde eingetragen.'
                : $slot['label'] . ': Kein passender neuer Backup gefunden.';
        } else {
            $messages[] = $slot['label'] . ': Aktive Person entfernt, aber kein Backup vorhanden.';
        }
        return true;
    }

    if ($backupId === $absentUserId) {
        $gender = get_user_gender($pdo, $absentUserId);
        $shift[$backupField] = null;
        $replacement = find_replacement($pdo, $slot['tag'], $gender, $shift, $absences, [$absentUserId]);
        $shift[$backupField] = $replacement;
        $messages[] = $replacement
            ? $slot['label'] . ': Abgemeldeter Backup wurde durch #' . $replacement . ' ersetzt.'
            : $slot['label'] . ': Abgemeldeter Backup entfernt, kein Ersatz gefunden.';
        return true;
    }

    return false;
}

function process_medics(PDO $pdo, array &$shift, int $absentUserId, array $absences, array &$messages): bool {
    $changed = false;
    $medics = normalise_ids($shift['medics'] ?? []);
    $backupMedics = normalise_ids($shift['b_medics'] ?? []);

    if (in_array($absentUserId, $medics, true)) {
        $medics = array_values(array_filter($medics, fn($id) => $id !== $absentUserId));
        $promoted = null;

        foreach ($backupMedics as $backupId) {
            if (!is_user_absent_for_shift($absences, $backupId, $shift)) {
                $promoted = $backupId;
                break;
            }
        }

        if ($promoted !== null) {
            $backupMedics = array_values(array_filter($backupMedics, fn($id) => $id !== $promoted));
            $medics[] = $promoted;
            $shift['medics'] = $medics;
            $shift['b_medics'] = $backupMedics;

            $gender = get_user_gender($pdo, $promoted);
            $replacement = find_replacement($pdo, 2, $gender, $shift, $absences, [$absentUserId, $promoted]);
            if ($replacement !== null) $backupMedics[] = $replacement;

            $messages[] = 'Sanitäter: Backup #' . $promoted . ' ist aktiv nachgerückt.';
            $messages[] = $replacement
                ? 'Sanitäter: Neuer Backup #' . $replacement . ' wurde eingetragen.'
                : 'Sanitäter: Kein passender neuer Backup gefunden.';
        } else {
            $messages[] = 'Sanitäter: Aktive Person entfernt, aber kein Backup vorhanden.';
        }
        $changed = true;
    }

    if (in_array($absentUserId, $backupMedics, true)) {
        $gender = get_user_gender($pdo, $absentUserId);
        $backupMedics = array_values(array_filter($backupMedics, fn($id) => $id !== $absentUserId));
        $shift['medics'] = $medics;
        $shift['b_medics'] = $backupMedics;

        $replacement = find_replacement($pdo, 2, $gender, $shift, $absences, [$absentUserId]);
        if ($replacement !== null) $backupMedics[] = $replacement;

        $messages[] = $replacement
            ? 'Sanitäter: Abgemeldeter Backup wurde durch #' . $replacement . ' ersetzt.'
            : 'Sanitäter: Abgemeldeter Backup entfernt, kein Ersatz gefunden.';
        $changed = true;
    }

    $shift['medics'] = array_values(array_unique($medics));
    $shift['b_medics'] = array_values(array_unique($backupMedics));
    return $changed;
}

function update_shift(PDO $pdo, array $shift): void {
    $stmt = $pdo->prepare(
        "UPDATE shifts
         SET leader_id = ?,
             backpack_id = ?,
             protocol_id = ?,
             medics = ?,
             b_leader_id = ?,
             b_backpack_id = ?,
             b_protocol_id = ?,
             b_medics = ?
         WHERE id = ?"
    );
    $stmt->execute([
        $shift['leader_id'] ?: null,
        $shift['backpack_id'] ?: null,
        $shift['protocol_id'] ?: null,
        json_encode(normalise_ids($shift['medics'] ?? [])),
        $shift['b_leader_id'] ?: null,
        $shift['b_backpack_id'] ?: null,
        $shift['b_protocol_id'] ?: null,
        json_encode(normalise_ids($shift['b_medics'] ?? [])),
        (int)$shift['id'],
    ]);
}

function restore_shift_snapshot(PDO $pdo, array $snapshot): void {
    update_shift($pdo, [
        'id' => $snapshot['id'],
        'leader_id' => $snapshot['leader_id'] ?? null,
        'backpack_id' => $snapshot['backpack_id'] ?? null,
        'protocol_id' => $snapshot['protocol_id'] ?? null,
        'medics' => $snapshot['medics'] ?? [],
        'b_leader_id' => $snapshot['b_leader_id'] ?? null,
        'b_backpack_id' => $snapshot['b_backpack_id'] ?? null,
        'b_protocol_id' => $snapshot['b_protocol_id'] ?? null,
        'b_medics' => $snapshot['b_medics'] ?? [],
    ]);
}

function status_for_shift(array $shift, int $userId, array $slotConfig): array {
    $active = [];
    $backup = [];

    foreach ($slotConfig as $slot) {
        if (!empty($shift[$slot['active']]) && (int)$shift[$slot['active']] === $userId) $active[] = $slot['label'];
        if (!empty($shift[$slot['backup']]) && (int)$shift[$slot['backup']] === $userId) $backup[] = $slot['label'];
    }
    if (in_array($userId, normalise_ids($shift['medics'] ?? []), true)) $active[] = 'Sanitäter';
    if (in_array($userId, normalise_ids($shift['b_medics'] ?? []), true)) $backup[] = 'Sanitäter';

    return ['active' => $active, 'backup' => $backup];
}

$absences = load_absences($pdo);
$messages = [];
$error = '';
$storageLabel = has_absences_table($pdo) ? 'Datenbanktabelle absences' : 'Keine absences-Tabelle gefunden';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'create_absence';

    if ($action === 'undo_absence') {
        $absenceId = (int)($_POST['absence_id'] ?? 0);
        $absence = null;
        foreach ($absences as $row) {
            if ((int)$row['id'] === $absenceId && (int)$row['user_id'] === $currentUserId) {
                $absence = $row;
                break;
            }
        }

        if (!$absence) {
            $error = 'Diese Abmeldung wurde nicht gefunden.';
        } else {
            try {
                $pdo->beginTransaction();
                foreach (($absence['shifts'] ?? []) as $snapshotPair) {
                    if (!empty($snapshotPair['before']) && is_array($snapshotPair['before'])) {
                        restore_shift_snapshot($pdo, $snapshotPair['before']);
                    }
                }
                delete_absence($pdo, $absences, $absence);
                $pdo->commit();
                $messages[] = 'Abmeldung wurde rückgängig gemacht.';
                $absences = load_absences($pdo);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Fehler: ' . $e->getMessage();
            }
        }
    } else {
        $mode = $_POST['absence_mode'] ?? 'today';
        $today = date('Y-m-d');
        $reason = trim($_POST['reason'] ?? '');

        if ($mode === 'range') {
            $startDate = $_POST['start_date'] ?? '';
            $endDate = $_POST['end_date'] ?? '';
        } else {
            $startDate = $today;
            $endDate = $today;
        }

        if (!$startDate || !$endDate || $endDate < $startDate) {
            $error = 'Bitte einen gültigen Zeitraum auswählen.';
        } elseif (user_has_absence_overlap($absences, $currentUserId, $startDate, $endDate)) {
            $error = 'Du bist für diesen Tag oder Zeitraum bereits abgemeldet.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT * FROM shifts WHERE DATE(start_time) BETWEEN ? AND ? ORDER BY start_time");
                $stmt->execute([$startDate, $endDate]);
                $affectedShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $shiftSnapshots = [];
                $changedCount = 0;
                $workingAbsences = $absences;
                $workingAbsences[] = [
                    'user_id' => $currentUserId,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'reason' => $reason,
                ];

                foreach ($affectedShifts as $shift) {
                    $before = shift_assignment_snapshot($shift);
                    $shift['medics'] = normalise_ids($shift['medics'] ?? []);
                    $shift['b_medics'] = normalise_ids($shift['b_medics'] ?? []);

                    $shiftMessages = [];
                    $changed = false;
                    foreach ($slotConfig as $slot) {
                        $changed = process_single_slot($pdo, $shift, $slot, $currentUserId, $workingAbsences, $shiftMessages) || $changed;
                    }
                    $changed = process_medics($pdo, $shift, $currentUserId, $workingAbsences, $shiftMessages) || $changed;

                    if ($changed) {
                        update_shift($pdo, $shift);
                        $changedCount++;
                        $shiftSnapshots[] = [
                            'shift_id' => (int)$shift['id'],
                            'before' => $before,
                            'after' => shift_assignment_snapshot($shift),
                        ];
                        foreach ($shiftMessages as $message) {
                            $messages[] = 'Shift #' . $shift['id'] . ': ' . $message;
                        }
                    }
                }

                insert_absence($pdo, $absences, [
                    'user_id' => $currentUserId,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'reason' => $reason,
                    'created_at' => date('Y-m-d H:i:s'),
                    'shifts' => $shiftSnapshots,
                ]);

                $pdo->commit();
                $messages[] = 'Abmeldung gespeichert für ' . h($startDate) . ' bis ' . h($endDate) . '.';
                if ($changedCount === 0) {
                    $messages[] = 'Du warst in diesem Zeitraum nicht eingeplant. Du bist trotzdem für den Zeitraum gesperrt und rückst nicht als Backup nach.';
                }
                $absences = load_absences($pdo);
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Fehler: ' . $e->getMessage();
            }
        }
    }
}

$viewDate = $_GET['date'] ?? date('Y-m-d');
$stmt = $pdo->prepare("SELECT * FROM shifts WHERE DATE(start_time) = ? ORDER BY start_time");
$stmt->execute([$viewDate]);
$dayShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$currentUser = db_query($pdo, "SELECT username, name FROM users WHERE id = ?", [$currentUserId])[0] ?? null;
include "header.php";
?>

<style>
    body { font-family: Arial, sans-serif; margin: 24px; color: #222; }
    .page { max-width: 980px; margin: 0 auto; }
    .danger-btn { width: 100%; border: none; background: #c62828; color: white; font-size: 28px; font-weight: bold; padding: 28px 20px; border-radius: 8px; cursor: pointer; margin: 14px 0 16px; }
    .panel { border: 1px solid #ddd; border-radius: 8px; padding: 18px; margin-bottom: 20px; background: #fff; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
    label { display: block; font-weight: bold; margin-bottom: 6px; }
    input[type="date"], textarea { width: 100%; box-sizing: border-box; padding: 9px; border: 1px solid #bbb; border-radius: 5px; font: inherit; }
    textarea { min-height: 72px; resize: vertical; }
    button { border: none; background: #0058BC; color: #fff; padding: 10px 16px; border-radius: 6px; cursor: pointer; }
    .undo-btn { background: #555; }
    .message { background: #e8f5e9; border: 1px solid #a5d6a7; padding: 10px 12px; border-radius: 6px; margin-bottom: 8px; }
    .error { background: #ffebee; border: 1px solid #ef9a9a; padding: 10px 12px; border-radius: 6px; margin-bottom: 12px; color: #b71c1c; }
    .shift, .history-row { border-top: 1px solid #eee; padding: 12px 0; }
    .badge { display: inline-block; padding: 4px 9px; border-radius: 999px; font-size: 13px; font-weight: bold; margin-right: 6px; }
    .active { background: #e3f2fd; color: #0d47a1; }
    .backup { background: #fff3e0; color: #e65100; }
    .none { background: #f5f5f5; color: #555; }
    .muted { color: #666; font-size: 13px; }
</style>

<div class="page">
    <h2>Abmelden</h2>
    <p>
        Angemeldet als <strong><?= h($currentUser['name'] ?? $currentUser['username'] ?? $currentUserId) ?></strong>.
        <span class="muted">Speicher: <?= h($storageLabel) ?></span>
    </p>

    <?php if ($error !== ''): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>
    <?php foreach ($messages as $message): ?>
        <div class="message"><?= $message ?></div>
    <?php endforeach; ?>

    <div class="panel">
        <form method="POST">
            <input type="hidden" name="action" value="create_absence">
            <input type="hidden" name="absence_mode" value="today">
            <label for="today_reason">Grund</label>
            <textarea id="today_reason" name="reason" placeholder="z. B. krank, Termin, privat"></textarea>
            <button class="danger-btn" type="submit">RAUS FÜR HEUTE</button>
        </form>

        <form method="POST">
            <input type="hidden" name="action" value="create_absence">
            <input type="hidden" name="absence_mode" value="range">
            <h3>Zeitraum in Zukunft abmelden</h3>
            <div class="grid">
                <div>
                    <label for="start_date">Von</label>
                    <input type="date" id="start_date" name="start_date" min="<?= h(date('Y-m-d')) ?>" value="<?= h(date('Y-m-d')) ?>" required>
                </div>
                <div>
                    <label for="end_date">Bis</label>
                    <input type="date" id="end_date" name="end_date" min="<?= h(date('Y-m-d')) ?>" value="<?= h(date('Y-m-d')) ?>" required>
                </div>
            </div>
            <p>
                <label for="range_reason">Grund</label>
                <textarea id="range_reason" name="reason" placeholder="z. B. Praktikum, Klassenfahrt, Termin"></textarea>
            </p>
            <p><button type="submit">Für Zeitraum abmelden</button></p>
        </form>
    </div>

    <div class="panel">
        <form method="GET">
            <div class="grid">
                <div>
                    <label for="date">Status anzeigen für</label>
                    <input type="date" id="date" name="date" value="<?= h($viewDate) ?>" required>
                </div>
                <div style="align-self:end;"><button type="submit">Status anzeigen</button></div>
            </div>
        </form>

        <h3>Status am <?= h($viewDate) ?></h3>
        <?php if (empty($dayShifts)): ?>
            <p><span class="badge none">Gar nicht eingeplant</span> Keine Shifts für diesen Tag gefunden.</p>
        <?php else: ?>
            <?php
            $plannedSomewhere = false;
            foreach ($dayShifts as $shift):
                $status = status_for_shift($shift, $currentUserId, $slotConfig);
                $isActive = !empty($status['active']);
                $isBackup = !empty($status['backup']);
                if ($isActive || $isBackup) $plannedSomewhere = true;
            ?>
                <div class="shift">
                    <strong>Shift #<?= h($shift['id']) ?></strong>
                    <?= h(date('H:i', strtotime((string)$shift['start_time']))) ?> -
                    <?= h(date('H:i', strtotime((string)$shift['end_time']))) ?>
                    <div style="margin-top:8px;">
                        <?php if ($isActive): ?><span class="badge active">AKTIV: <?= h(implode(', ', $status['active'])) ?></span><?php endif; ?>
                        <?php if ($isBackup): ?><span class="badge backup">BACKUP: <?= h(implode(', ', $status['backup'])) ?></span><?php endif; ?>
                        <?php if (!$isActive && !$isBackup): ?><span class="badge none">Gar nicht eingeplant</span><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if (!$plannedSomewhere): ?>
                <p><strong>Zusammenfassung:</strong> Du bist an diesem Tag in keiner Shift eingeplant.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="panel">
        <h3>History</h3>
        <?php
        $ownAbsences = array_values(array_filter($absences, fn($absence) => (int)$absence['user_id'] === $currentUserId));
        ?>
        <?php if (empty($ownAbsences)): ?>
            <p>Noch keine Abmeldungen gespeichert.</p>
        <?php else: ?>
            <?php foreach ($ownAbsences as $absence): ?>
                <div class="history-row">
                    <strong><?= h($absence['start_date']) ?> bis <?= h($absence['end_date']) ?></strong>
                    <div class="muted">Gespeichert: <?= h($absence['created_at'] ?? '') ?></div>
                    <?php if (($absence['reason'] ?? '') !== ''): ?>
                        <p><strong>Grund:</strong> <?= h($absence['reason']) ?></p>
                    <?php endif; ?>
                    <p class="muted"><?= count($absence['shifts'] ?? []) ?> Shift-Änderung(en) gespeichert.</p>
                    <form method="POST" onsubmit="return confirm('Diese Abmeldung wirklich rückgängig machen? Die betroffenen Shift-Zuordnungen werden auf den gespeicherten Zustand zurückgesetzt.');">
                        <input type="hidden" name="action" value="undo_absence">
                        <input type="hidden" name="absence_id" value="<?= h($absence['id']) ?>">
                        <button class="undo-btn" type="submit">Rückgängig machen</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
