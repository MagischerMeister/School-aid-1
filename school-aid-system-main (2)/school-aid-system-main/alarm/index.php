<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/alarm.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login/');
    exit();
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function has_alarm_table(PDO $pdo): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }

    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'alarm'");
        $exists = (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        $exists = false;
    }

    return $exists;
}

function alarm_has_active_column(PDO $pdo): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM alarm LIKE 'active'");
        $exists = (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        $exists = false;
    }

    return $exists;
}

function current_shift_id(PDO $pdo): ?int
{
    $shift = current_alarm_shift($pdo);
    return $shift ? (int)($shift['id'] ?? 0) : null;
}

$message = '';
$error = '';
$pendingAlarm = null;
$noActiveShiftMessage = 'Die Alarmfunktion ist deaktiviert, da aktuell keine Schulsanitäter verfügbar sind.';
$noActiveShiftMessage2 = 'Bitte wenden Sie sich an das Sekretariat oder direkt an den Notruf (112).';

$severityLabels = [
    1 => 'Leicht',
    2 => 'Mittel',
    3 => 'Schwer',
];

$alarmVisuals = [
    1 => [
        'stripes' => BASE_URL . '/img/alarm-button-stripes-1.svg',
        'button' => BASE_URL . '/img/alarm-button-1.svg',
        'glass_closed' => BASE_URL . '/img/alarm-glass-1-closed.svg',
        'glass_half' => BASE_URL . '/img/alarm-glass-1-half.svg',
        'glass_open' => BASE_URL . '/img/alarm-glass-1-open.svg',
        'text' => BASE_URL . '/img/alarm-text-1.svg',
        'icon' => BASE_URL . '/img/alarm-icon-1.svg',
    ],
    2 => [
        'stripes' => BASE_URL . '/img/alarm-button-stripes-2.svg',
        'button' => BASE_URL . '/img/alarm-button-2.svg',
        'glass_closed' => BASE_URL . '/img/alarm-glass-2-closed.svg',
        'glass_half' => BASE_URL . '/img/alarm-glass-2-half.svg',
        'glass_open' => BASE_URL . '/img/alarm-glass-2-open.svg',
        'text' => BASE_URL . '/img/alarm-text-2.svg',
        'icon' => BASE_URL . '/img/alarm-icon-2.svg',
    ],
    3 => [
        'stripes' => BASE_URL . '/img/alarm-button-stripes-3.svg',
        'button' => BASE_URL . '/img/alarm-button-3.svg',
        'glass_closed' => BASE_URL . '/img/alarm-glass-3-closed.svg',
        'glass_half' => BASE_URL . '/img/alarm-glass-3-half.svg',
        'glass_open' => BASE_URL . '/img/alarm-glass-3-open.svg',
        'text' => BASE_URL . '/img/alarm-text-3.svg',
        'icon' => BASE_URL . '/img/alarm-icon-3.svg',
    ],
];

$activeShiftId = current_shift_id($pdo);
$alarmAvailable = $activeShiftId !== null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    try {
        if (!has_alarm_table($pdo)) {
            throw new Exception('Die Tabelle alarm wurde nicht gefunden.');
        }

        if ($action === 'create_alarm') {
            $severity = (int)($_POST['severity'] ?? 0);

            if (!isset($severityLabels[$severity])) {
                throw new Exception('Bitte eine Alarmstufe auswählen.');
            }

            $shiftId = current_shift_id($pdo);
            if ($shiftId === null) {
                throw new Exception($noActiveShiftMessage);
            }

            if (ensure_alarm_active_column($pdo)) {
                db_query($pdo, "UPDATE alarm SET active = 0 WHERE active = 1");
                $result = db_query(
                    $pdo,
                    "INSERT INTO alarm (shift_id, location, severity, reason, time, active)
                     VALUES (:shift_id, NULL, :severity, NULL, NOW(), 1)",
                    [
                        'shift_id' => $shiftId,
                        'severity' => $severity,
                    ]
                );
            } else {
                $result = db_query(
                    $pdo,
                    "INSERT INTO alarm (shift_id, location, severity, reason, time)
                     VALUES (:shift_id, NULL, :severity, NULL, NOW())",
                    [
                        'shift_id' => $shiftId,
                        'severity' => $severity,
                    ]
                );
            }

            $alarmId = (int)$result['lastInsertId'];
            $_SESSION['pending_alarm_id'] = $alarmId;

            $createdAlarm = get_alarm_by_id($pdo, $alarmId);
            if ($createdAlarm !== null) {
                notify_shift_users_for_alarm($pdo, $createdAlarm);
            }

            header('Location: ' . BASE_URL . '/alarm/?alarm_id=' . $alarmId);
            exit();
        }

        if ($action === 'update_alarm') {
            $alarmId = (int)($_POST['alarm_id'] ?? 0);
            $location = trim((string)($_POST['location'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));

            if ($alarmId <= 0) {
                throw new Exception('Kein offener Alarm ausgewählt.');
            }
            if (get_active_alarm_by_id($pdo, $alarmId) === null) {
                throw new Exception('Dieser Alarm ist nicht mehr aktiv und kann nicht bearbeitet werden.');
            }
            if ($location === '') {
                throw new Exception('Bitte einen Ort auswählen oder eintragen.');
            }
            if ($reason === '') {
                throw new Exception('Bitte eine Verletzungsart auswählen oder eintragen.');
            }
            if (mb_strlen($location) > 255 || mb_strlen($reason) > 255) {
                throw new Exception('Ort und Verletzungsart dürfen maximal 255 Zeichen lang sein.');
            }

            db_query(
                $pdo,
                "UPDATE alarm
                 SET location = :location, reason = :reason
                 WHERE id = :id AND active = 1",
                [
                    'id' => $alarmId,
                    'location' => $location,
                    'reason' => $reason,
                ]
            );

            unset($_SESSION['pending_alarm_id']);
            header('Location: ' . BASE_URL . '/alarm/?saved=' . $alarmId);
            exit();
        }

        if ($action === 'autosave_alarm_field') {
            header('Content-Type: application/json; charset=UTF-8');

            $alarmId = (int)($_POST['alarm_id'] ?? 0);
            $field = (string)($_POST['field'] ?? '');
            $value = trim((string)($_POST['value'] ?? ''));
            $allowedFields = ['location', 'reason'];

            if ($alarmId <= 0) {
                throw new Exception('Kein offener Alarm ausgewählt.');
            }
            if (get_active_alarm_by_id($pdo, $alarmId) === null) {
                throw new Exception('Dieser Alarm ist nicht mehr aktiv und kann nicht bearbeitet werden.');
            }
            if (!in_array($field, $allowedFields, true)) {
                throw new Exception('Dieses Feld kann nicht automatisch gespeichert werden.');
            }
            if (mb_strlen($value) > 255) {
                throw new Exception('Der Wert darf maximal 255 Zeichen lang sein.');
            }

            db_query(
                $pdo,
                "UPDATE alarm SET {$field} = :value WHERE id = :id AND active = 1",
                [
                    'id' => $alarmId,
                    'value' => $value !== '' ? $value : null,
                ]
            );

            $updatedAlarm = get_alarm_by_id($pdo, $alarmId);
            $notifyResult = $updatedAlarm !== null
                ? notify_alarm_update_for_alarm($pdo, $updatedAlarm)
                : null;

            echo json_encode([
                'ok' => true,
                'field' => $field,
                'value' => $value,
                'notified' => $notifyResult,
            ]);
            exit();
        }

        throw new Exception('Unbekannte Aktion.');
    } catch (Exception $e) {
        if (($action ?? '') === 'autosave_alarm_field') {
            http_response_code(422);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit();
        }
        $error = $e->getMessage();
    }
}

$requestedAlarmId = (int)($_GET['alarm_id'] ?? 0);

if (has_alarm_table($pdo) && ensure_alarm_active_column($pdo)) {
    if ($requestedAlarmId > 0) {
        $pendingAlarm = db_query(
            $pdo,
            "SELECT id, shift_id, location, severity, reason, time, active
             FROM alarm
             WHERE id = :id AND active = 1
             LIMIT 1",
            ['id' => $requestedAlarmId]
        )[0] ?? null;
    }

    if ($pendingAlarm === null) {
        $pendingAlarm = db_query(
            $pdo,
            "SELECT id, shift_id, location, severity, reason, time, active
             FROM alarm
             WHERE active = 1
             ORDER BY time DESC, id DESC
             LIMIT 1"
        )[0] ?? null;
    }

    if ($pendingAlarm !== null) {
        $_SESSION['pending_alarm_id'] = (int)$pendingAlarm['id'];
    } else {
        unset($_SESSION['pending_alarm_id']);
    }
}

$showRedirectCountdown = false;
$currentUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
$currentShift = current_alarm_shift($pdo);
$backupRoles = [];

if ($currentShift && $currentUserId > 0) {
    $backupFields = [
        'Einsatzleiter' => 'b_leader_id',
        'Rucksackträger' => 'b_backpack_id',
        'Protokoll' => 'b_protocol_id',
    ];

    foreach ($backupFields as $label => $field) {
        if (!empty($currentShift[$field]) && (int)$currentShift[$field] === $currentUserId) {
            $backupRoles[] = $label;
        }
    }

    $backupMedics = decode_id_list($currentShift['b_medics'] ?? '[]');
    if (in_array($currentUserId, $backupMedics, true)) {
        $backupRoles[] = 'Sanitäter';
    }
}

$backupInfoText = '';
if (!empty($backupRoles)) {
    $backupInfoText = 'Du bist als Backup-Person eingeteilt für ' . implode(', ', $backupRoles) . '.';
}

if ($pendingAlarm !== null && isset($_SESSION['pending_alarm_id']) && $_SESSION['pending_alarm_id'] === $requestedAlarmId) {
    $showRedirectCountdown = true;
    unset($_SESSION['pending_alarm_id']);
}

if (isset($_GET['saved'])) {
    $message = 'Alarm wurde vollständig gespeichert.';
}

$recentAlarms = has_alarm_table($pdo)
    ? db_query($pdo, "SELECT id, shift_id, location, severity, reason, time FROM alarm ORDER BY time DESC, id DESC LIMIT 12")
    : [];

$GLOBALS['APP_STYLES_LOADED'] = true;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alarmmelder</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page">
    <div class="page-head">
        <div>
            <h1>Alarmmelder</h1>
            <p class="muted">Alarmstufe auslösen und den aktiven Alarm direkt bearbeiten.</p>
        </div>
    </div>

    <?php if ($message !== ''): ?>
        <div class="message"><?= h($message) ?></div>
    <?php endif; ?>
    <?php if ($error !== '' && $error !== $noActiveShiftMessage): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>
    <section class="panel alarm-panel">
        <h2>Alarmstufe</h2>
        <p class="muted alarm-hint">
            <?= $alarmAvailable
                ? 'Zum Auslösen zuerst die Schutzhaube öffnen, dann denselben Alarmknopf bestätigen.'
                : '' ?>
        </p>
        <div class="alarm-buttons<?= $alarmAvailable ? '' : ' alarm-buttons-unavailable' ?>">
            <?php if (!$alarmAvailable): ?>
                <div class="warning-container">
                    <div class="warning-wrap">
                        <img class="warning-icon" src="<?= BASE_URL . '/img/icons/warning2.png' ?>" alt="">
                        <div class="no-shift-alarm-warning" role="alert">
                            <?= h($noActiveShiftMessage) ?>
                        </div>
                    </div>

                    <div class="warning-wrap">
                        <img class="warning-icon" src="<?= BASE_URL . '/img/icons/emergencyphone2.png' ?>" alt="">
                        <div class="no-shift-alarm-warning warning_green" role="alert">
                            <?= h($noActiveShiftMessage2) ?>
                        </div>
                    </div>

                </div>
            <?php endif; ?>
            <?php foreach ($severityLabels as $severity => $label): ?>
                <form method="POST" class="alarm-form">
                    <input type="hidden" name="action" value="create_alarm">
                    <input type="hidden" name="severity" value="<?= h($severity) ?>">
                    <button
                        type="submit"
                        class="alarm-trigger severity-<?= h($severity) ?><?= $alarmAvailable ? '' : ' is-disabled' ?>"
                        aria-label="<?= $alarmAvailable ? 'Alarmstufe ' . h($label) . ': Schutzhaube öffnen' : h($noActiveShiftMessage) ?>"
                        <?= $alarmAvailable ? '' : 'disabled aria-disabled="true"' ?>
                    >
                        <span class="alarm-svg-stack" aria-hidden="true">
                            <img src="<?= h($alarmVisuals[$severity]['stripes']) ?>" alt="" class="alarm-svg alarm-svg-stripes">
                            <img src="<?= h($alarmVisuals[$severity]['button']) ?>" alt="" class="alarm-svg alarm-svg-button">
                            <img src="<?= h($alarmVisuals[$severity]['icon']) ?>" alt="" class="alarm-svg alarm-svg-icon">
                            <img src="<?= h($alarmVisuals[$severity]['text']) ?>" alt="" class="alarm-svg alarm-svg-text">
                            <img
                                src="<?= h($alarmVisuals[$severity]['glass_closed']) ?>"
                                alt=""
                                class="alarm-svg alarm-svg-glass"
                                data-glass-closed="<?= h($alarmVisuals[$severity]['glass_closed']) ?>"
                                data-glass-half="<?= h($alarmVisuals[$severity]['glass_half']) ?>"
                                data-glass-open="<?= h($alarmVisuals[$severity]['glass_open']) ?>"
                            >
                        </span>
                        <span class="alarm-label visually-hidden">Alarmstufe <?= h($label) ?></span>
                        <small class="alarm-state visually-hidden" data-closed="Schutzhaube öffnen" data-open="Nochmal drücken zum Auslösen">Schutzhaube öffnen</small>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($pendingAlarm !== null): ?>
        <section class="section panel alarm-detail-panel severity-<?= h((int)$pendingAlarm['severity']) ?>">
            <div class="active-alarm">
                <div>
                    <h2>Alarm #<?= h($pendingAlarm['id']) ?> bearbeiten</h2>
                    <p class="muted">
                        Ausgelöst um
                        <?= h($pendingAlarm['time'] ? date('d.m.Y H:i', strtotime((string)$pendingAlarm['time'])) : '-') ?>,
                        Stufe <?= h($severityLabels[(int)$pendingAlarm['severity']] ?? $pendingAlarm['severity']) ?>.
                    </p>
                    <?php if ($backupInfoText !== ''): ?>
                        <p class="muted alarm-backup-info"><?= h($backupInfoText) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" class="form-stack alarm-detail-form">
                <input type="hidden" name="action" value="update_alarm">
                <input type="hidden" name="alarm_id" value="<?= h($pendingAlarm['id']) ?>">
                <div class="form-group">
                    <label for="location">Ort</label>
                    <input id="location" name="location" list="location-options" maxlength="255" value="<?= h($pendingAlarm['location']) ?>" data-autosave-field="location" required autofocus>
                    <datalist id="location-options">
                        <option value="Pausenhof">
                        <option value="Turnhalle">
                        <option value="Klassenzimmer">
                        <option value="Sekretariat">
                        <option value="Aula">
                    </datalist>
                </div>

                <div class="form-group">
                    <label for="reason">Verletzungsart</label>
                    <input id="reason" name="reason" list="reason-options" maxlength="255" value="<?= h($pendingAlarm['reason']) ?>" data-autosave-field="reason" required>
                    <datalist id="reason-options">
                        <option value="Schürfwunde">
                        <option value="Prellung">
                        <option value="Schnittverletzung">
                        <option value="Verstauchung">
                        <option value="Kreislauf">
                        <option value="Kopfschmerzen">
                        <option value="Sonstiges">
                    </datalist>
                </div>
                <p class="muted autosave-status" aria-live="polite">Änderungen werden automatisch gespeichert.</p>
            </form>
        </section>
    <?php else: ?>
        <section class="section panel">
            <h2>Kein aktiver Alarm</h2>
            <p class="muted">Aktuell ist kein Einsatz offen. Sobald ein Alarm ausgel&ouml;st wird, kannst du ihn hier bearbeiten.</p>
        </section>
    <?php endif; ?>

    <section class="section panel">
        <h2>Letzte Alarme</h2>
        <?php if (empty($recentAlarms)): ?>
            <p class="muted">Noch keine Alarme gespeichert.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Zeit</th>
                        <th>Schicht</th>
                        <th>Ort</th>
                        <th>Stufe</th>
                        <th>Verletzungsart</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentAlarms as $alarm): ?>
                        <tr>
                            <td><?= h($alarm['id']) ?></td>
                            <td><?= h($alarm['time'] ? date('d.m.Y H:i', strtotime((string)$alarm['time'])) : '-') ?></td>
                            <td><?= h($alarm['shift_id'] ? '#' . $alarm['shift_id'] : '-') ?></td>
                            <td><?= h($alarm['location'] ?: '-') ?></td>
                            <td><?= h($severityLabels[(int)$alarm['severity']] ?? ($alarm['severity'] ?? '-')) ?></td>
                            <td><?= h($alarm['reason'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
<script>
document.querySelectorAll('.alarm-form').forEach((form) => {
    const button = form.querySelector('.alarm-trigger');
    const state = form.querySelector('.alarm-state');
    const glass = form.querySelector('.alarm-svg-glass');

    if (!button || button.disabled || !state || !glass) {
        return;
    }

    [glass.dataset.glassClosed, glass.dataset.glassHalf, glass.dataset.glassOpen].forEach((src) => {
        const image = new Image();
        image.src = src;
    });

    form.addEventListener('submit', async (event) => {
        if (button.classList.contains('is-animating')) {
            event.preventDefault();
            return;
        }

        if (!button.classList.contains('is-armed')) {
            event.preventDefault();
            document.querySelectorAll('.alarm-trigger.is-armed').forEach((armedButton) => {
                if (armedButton !== button) {
                    armedButton.classList.remove('is-armed');
                    const armedForm = armedButton.closest('.alarm-form');
                    const armedState = armedForm ? armedForm.querySelector('.alarm-state') : null;
                    const armedGlass = armedForm ? armedForm.querySelector('.alarm-svg-glass') : null;
                    if (armedState && armedGlass) {
                        armedState.textContent = armedState.dataset.closed;
                        armedButton.setAttribute('aria-label', armedButton.getAttribute('aria-label').replace(armedState.dataset.open, armedState.dataset.closed));
                        armedGlass.src = armedGlass.dataset.glassClosed;
                    }
                }
            });

            button.classList.add('is-animating');
            glass.src = glass.dataset.glassHalf;
            await new Promise((resolve) => window.setTimeout(resolve, 130));
            glass.src = glass.dataset.glassOpen;
            await new Promise((resolve) => window.setTimeout(resolve, 130));
            button.classList.remove('is-animating');
            button.classList.add('is-armed');
            state.textContent = state.dataset.open;
            button.setAttribute('aria-label', button.getAttribute('aria-label').replace(state.dataset.closed, state.dataset.open));
        }
    });
});

document.querySelectorAll('.alarm-detail-form').forEach((form) => {
    const alarmId = form.querySelector('input[name="alarm_id"]').value;
    const status = form.querySelector('.autosave-status');
    const fields = form.querySelectorAll('[data-autosave-field]');
    status.textContent = '\u00c4nderungen werden automatisch gespeichert.';

    form.addEventListener('submit', (event) => {
        event.preventDefault();
    });

    fields.forEach((field) => {
        field.dataset.savedValue = field.value.trim();

        field.addEventListener('blur', async () => {
            const value = field.value.trim();

            if (value === field.dataset.savedValue) {
                return;
            }

            const data = new FormData();
            data.append('action', 'autosave_alarm_field');
            data.append('alarm_id', alarmId);
            data.append('field', field.dataset.autosaveField);
            data.append('value', value);

            field.classList.add('is-saving');
            status.textContent = 'Speichere...';

            try {
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    body: data,
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const result = await response.json();

                if (!response.ok || !result.ok) {
                    throw new Error(result.error || 'Speichern fehlgeschlagen.');
                }

                field.dataset.savedValue = value;
                status.textContent = 'Gespeichert.';
            } catch (error) {
                status.textContent = error.message;
            } finally {
                field.classList.remove('is-saving');
            }
        });

        let saveTimer = null;
        field.addEventListener('input', () => {
            window.clearTimeout(saveTimer);
            status.textContent = 'Nicht gespeicherte Änderung...';
            saveTimer = window.setTimeout(() => {
                field.dispatchEvent(new Event('blur'));
            }, 450);
        });

        field.addEventListener('change', () => {
            window.clearTimeout(saveTimer);
            field.dispatchEvent(new Event('blur'));
        });
    });

});
</script>
</body>
</html>
