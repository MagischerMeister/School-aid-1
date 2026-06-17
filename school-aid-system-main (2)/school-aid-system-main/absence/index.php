<?php
header('Content-Type: text/html; charset=UTF-8');
date_default_timezone_set('Europe/Berlin');

require_once __DIR__ . "/../php/core/core.php";
require_once __DIR__ . "/../php/core/db_connection.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/");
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
        'starts_at' => (string)$startsAt,
        'ends_at' => (string)$endsAt,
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
            'starts_at' => $absence['starts_at'] ?? ($absence['start_date'] . ' 00:00:00'),
            'ends_at' => $absence['ends_at'] ?? ($absence['end_date'] . ' 23:59:59'),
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
    $rangeStart = strlen($startDate) <= 10 ? $startDate . ' 00:00:00' : $startDate;
    $rangeEnd = strlen($endDate) <= 10 ? $endDate . ' 23:59:59' : $endDate;
    $absenceStart = $absence['starts_at'] ?? (($absence['start_date'] ?? '') . ' 00:00:00');
    $absenceEnd = $absence['ends_at'] ?? (($absence['end_date'] ?? '') . ' 23:59:59');

    return (int)($absence['user_id'] ?? 0) === $userId
        && $absenceStart < $rangeEnd
        && $absenceEnd > $rangeStart;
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
    foreach ($absences as $absence) {
        if (absence_overlaps_range($absence, $userId, (string)$shift['start_time'], (string)$shift['end_time'])) {
            return true;
        }
    }
    return false;
}

function school_lessons(): array {
    return [
        '1' => ['label' => '1. Stunde (08:00 - 08:45)', 'start' => '08:00', 'end' => '08:45'],
        '2' => ['label' => '2. Stunde (08:45 - 09:30)', 'start' => '08:45', 'end' => '09:30'],
        '3' => ['label' => '3. Stunde (09:45 - 10:30)', 'start' => '09:45', 'end' => '10:30'],
        '4' => ['label' => '4. Stunde (10:30 - 11:15)', 'start' => '10:30', 'end' => '11:15'],
        '5' => ['label' => '5. Stunde (11:30 - 12:15)', 'start' => '11:30', 'end' => '12:15'],
        '6' => ['label' => '6. Stunde (12:15 - 13:00)', 'start' => '12:15', 'end' => '13:00'],
        '7' => ['label' => '7. Stunde (13:05 - 13:50)', 'start' => '13:05', 'end' => '13:50'],
        '8' => ['label' => '8. Stunde (13:50 - 14:35)', 'start' => '13:50', 'end' => '14:35'],
        '9' => ['label' => '9. Stunde (14:45 - 15:30)', 'start' => '14:45', 'end' => '15:30'],
        '10' => ['label' => '10. Stunde (15:30 - 16:15)', 'start' => '15:30', 'end' => '16:15'],
    ];
}

function current_school_lesson_key(): string {
    $now = date('H:i');
    $fallback = '1';

    foreach (school_lessons() as $key => $lesson) {
        if ($now >= $lesson['start'] && $now <= $lesson['end']) {
            return (string)$key;
        }
        if ($now < $lesson['start']) {
            return (string)$key;
        }
        $fallback = (string)$key;
    }

    return $fallback;
}

function valid_time_or_empty(string $value): string {
    return preg_match('/^\d{2}:\d{2}$/', $value) ? $value : '';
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
                $messages[] = 'Abmeldung wurde zurückgezogen.';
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
        $startDateTime = '';
        $endDateTime = '';

        if ($mode === 'range') {
            $startDate = $_POST['start_date'] ?? '';
            $endDate = $_POST['end_date'] ?? '';
            $startDateTime = $startDate ? $startDate . ' 00:00:00' : '';
            $endDateTime = $endDate ? $endDate . ' 23:59:59' : '';
        } elseif ($mode === 'lesson') {
            $lesson = school_lessons()[(string)($_POST['lesson'] ?? '')] ?? null;
            if ($lesson === null) {
                $startDate = '';
                $endDate = '';
            } else {
                $startDate = $today;
                $endDate = $today;
                $startDateTime = $today . ' ' . $lesson['start'] . ':00';
                $endDateTime = $today . ' ' . $lesson['end'] . ':00';
                $reason = trim($reason !== '' ? $reason : $lesson['label']);
            }
        } else {
            $startDate = $today;
            $endDate = $today;
            $startTime = valid_time_or_empty(trim($_POST['start_time'] ?? ''));
            $endTime = valid_time_or_empty(trim($_POST['end_time'] ?? ''));
            $startDateTime = $today . ' ' . ($startTime !== '' ? $startTime : '00:00') . ':00';
            $endDateTime = $today . ' ' . ($endTime !== '' ? $endTime : '23:59') . ':59';
        }

        if (!$startDate || !$endDate || $endDate < $startDate) {
            $error = 'Bitte einen gültigen Zeitraum auswählen.';
        } elseif (!$startDateTime || !$endDateTime || $endDateTime <= $startDateTime) {
            $error = 'Bitte eine gültige Uhrzeit auswählen.';
        } elseif (user_has_absence_overlap($absences, $currentUserId, $startDateTime, $endDateTime)) {
            $error = 'Du bist für diesen Tag oder Zeitraum bereits abgemeldet.';
        } else {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare("SELECT * FROM shifts WHERE start_time <= ? AND end_time >= ? ORDER BY start_time");
                $stmt->execute([$endDateTime, $startDateTime]);
                $affectedShifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $shiftSnapshots = [];
                $changedCount = 0;
                $workingAbsences = $absences;
                $workingAbsences[] = [
                    'user_id' => $currentUserId,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'starts_at' => $startDateTime,
                    'ends_at' => $endDateTime,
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
                    'starts_at' => $startDateTime,
                    'ends_at' => $endDateTime,
                    'reason' => $reason,
                    'created_at' => date('Y-m-d H:i:s'),
                    'shifts' => $shiftSnapshots,
                ]);

                $pdo->commit();
                $messages[] = 'Abmeldung gespeichert für ' . h(date('d.m.Y H:i', strtotime($startDateTime))) . ' bis ' . h(date('d.m.Y H:i', strtotime($endDateTime))) . '.';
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

$currentUser = db_query($pdo, "SELECT username, name FROM users WHERE id = ?", [$currentUserId])[0] ?? null;
$GLOBALS['APP_STYLES_LOADED'] = true;
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Absenzen</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/absence.css">
</head>
<body>
<?php require_once __DIR__ . "/../php/header.php"; ?>

<main class="app-page absence-page">
    <div class="absence-hero">
        <div>
            <h1>Absenzen</h1>
            <p class="muted">Angemeldet als <strong><?= h($currentUser['name'] ?? $currentUser['username'] ?? $currentUserId) ?></strong>.</p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>
    <?php foreach ($messages as $message): ?>
        <div class="message"><?= $message ?></div>
    <?php endforeach; ?>

    <div class="absence-layout">
    <section class="absence-panel">
        <div class="absence-panel-head">
            <h2>Abwesenheit eintragen</h2>
            <p class="muted">Heute schnell abmelden oder einen Zeitraum im Voraus planen.</p>
        </div>
        <div class="absence-actions">
        <div class="absence-card emergency">
            <h3>Heute abmelden</h3>
        <form method="POST">
            <input type="hidden" name="action" value="create_absence">
            <input type="hidden" name="absence_mode" value="today">
            <div class="grid">
                <div>
                    <label for="today_start_time">Von Uhrzeit (optional)</label>
                    <input type="time" id="today_start_time" name="start_time">
                </div>
                <div>
                    <label for="today_end_time">Bis Uhrzeit (optional)</label>
                    <input type="time" id="today_end_time" name="end_time">
                </div>
            </div>
            <label for="today_reason">Grund</label>
            <textarea id="today_reason" name="reason" placeholder="z. B. krank, Termin, privat"></textarea>
            <button class="danger-btn" type="submit">Heute abmelden</button>
        </form>
        </div>

        <div class="absence-card">
        <form method="POST">
            <input type="hidden" name="action" value="create_absence">
            <input type="hidden" name="absence_mode" value="lesson">
            <h3>Heute für eine Schulstunde abmelden</h3>
            <p class="today-note">Gilt nur für heute, <?= h(date('d.m.Y')) ?>.</p>
            <label for="lesson">Schulstunde</label>
            <select id="lesson" name="lesson" required>
                <?php $currentLessonKey = current_school_lesson_key(); ?>
                <?php foreach (school_lessons() as $key => $lesson): ?>
                    <option value="<?= h($key) ?>" <?= (string)$key === $currentLessonKey ? 'selected' : '' ?>><?= h($lesson['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <p>
                <label for="lesson_reason">Grund</label>
                <textarea id="lesson_reason" name="reason" placeholder="optional"></textarea>
            </p>
            <p><button type="submit">Heute für Schulstunde abmelden</button></p>
        </form>
        </div>

        <div class="absence-card">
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
        </div>
    </section>

    <section class="absence-panel">
        <div class="absence-panel-head">
            <h2>Meine Abmeldungen</h2>
            <p class="muted">Du siehst sofort, wann du abgemeldet bist und kannst eine Abmeldung zurückziehen.</p>
        </div>
        <?php
        $ownAbsences = array_values(array_filter($absences, fn($absence) => (int)$absence['user_id'] === $currentUserId));
        $todayDate = date('Y-m-d');
        ?>
        <?php if (empty($ownAbsences)): ?>
            <p>Noch keine Abmeldungen gespeichert.</p>
        <?php else: ?>
            <?php foreach ($ownAbsences as $absence): ?>
                <div class="history-row">
                    <strong><?= h(date('d.m.Y H:i', strtotime((string)$absence['starts_at']))) ?> bis <?= h(date('d.m.Y H:i', strtotime((string)$absence['ends_at']))) ?></strong>
                    <?php
                    $absenceStatus = 'Abgelaufen';
                    $absenceBadge = 'none';
                    if (($absence['start_date'] ?? '') <= $todayDate && ($absence['end_date'] ?? '') >= $todayDate) {
                        $absenceStatus = 'Jetzt abgemeldet';
                        $absenceBadge = 'active';
                    } elseif (($absence['start_date'] ?? '') > $todayDate) {
                        $absenceStatus = 'Geplant';
                        $absenceBadge = 'backup';
                    }
                    ?>
                    <div class="absence-status-line">
                        <span class="badge <?= h($absenceBadge) ?>"><?= h($absenceStatus) ?></span>
                        <span class="muted">Eingetragen am <?= h($absence['created_at'] ?? '-') ?></span>
                    </div>
                    <?php if (($absence['reason'] ?? '') !== ''): ?>
                        <p><strong>Grund:</strong> <?= h($absence['reason']) ?></p>
                    <?php endif; ?>
                    <form method="POST" onsubmit="return confirm('Diese Abmeldung wirklich zurückziehen?');">
                        <input type="hidden" name="action" value="undo_absence">
                        <input type="hidden" name="absence_id" value="<?= h($absence['id']) ?>">
                        <button class="undo-btn" type="submit">Zurückziehen</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
    </div>
</main>

</body>
</html>
