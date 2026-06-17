<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/alarm.php';
require_once __DIR__ . '/../calendar/shift_repeat.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login/');
    exit();
}

date_default_timezone_set('Europe/Berlin');

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function dashboard_query(PDO $pdo, string $sql, array $params = []): array
{
    try {
        return db_query($pdo, $sql, $params);
    } catch (Throwable $e) {
        return [];
    }
}

function dashboard_one(PDO $pdo, string $sql, array $params = []): ?array
{
    $rows = dashboard_query($pdo, $sql, $params);
    return $rows[0] ?? null;
}

function dashboard_count(PDO $pdo, string $sql, array $params = []): int
{
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function dashboard_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];

    if (isset($cache[$table])) {
        return $cache[$table];
    }

    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute([$table]);
        $cache[$table] = (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $cache[$table] = false;
    }

    return $cache[$table];
}

function dashboard_column_exists(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        $cache[$key] = (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function dashboard_ids($value): array
{
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        $value = is_array($decoded) ? $decoded : [];
    }

    if (!is_array($value)) {
        return [];
    }

    return array_values(array_unique(array_filter(array_map('intval', $value), fn($id) => $id > 0)));
}

function dashboard_format_dt(?string $value, string $format = 'd.m.Y H:i'): string
{
    if (!$value) {
        return '-';
    }

    try {
        return (new DateTime($value))->format($format);
    } catch (Throwable $e) {
        return (string)$value;
    }
}

function dashboard_shift_active_ids(array $shift): array
{
    return array_values(array_unique(array_filter(array_merge(
        [(int)($shift['leader_id'] ?? 0), (int)($shift['backpack_id'] ?? 0), (int)($shift['protocol_id'] ?? 0)],
        dashboard_ids($shift['medics'] ?? [])
    ))));
}

function dashboard_shift_backup_ids(array $shift): array
{
    return array_values(array_unique(array_filter(array_merge(
        [(int)($shift['b_leader_id'] ?? 0), (int)($shift['b_backpack_id'] ?? 0), (int)($shift['b_protocol_id'] ?? 0)],
        dashboard_ids($shift['b_medics'] ?? [])
    ))));
}

function dashboard_user_shift_roles(array $shift, int $userId, bool $backup): array
{
    $roles = [];
    $fields = $backup
        ? [
            'b_leader_id' => 'Einsatzleiter',
            'b_backpack_id' => 'Rucksackträger',
            'b_protocol_id' => 'Protokoll',
        ]
        : [
            'leader_id' => 'Einsatzleiter',
            'backpack_id' => 'Rucksackträger',
            'protocol_id' => 'Protokoll',
        ];

    foreach ($fields as $field => $label) {
        if (!empty($shift[$field]) && (int)$shift[$field] === $userId) {
            $roles[] = $label;
        }
    }

    $medicField = $backup ? 'b_medics' : 'medics';
    if (in_array($userId, dashboard_ids($shift[$medicField] ?? []), true)) {
        $roles[] = 'Sanitäter';
    }

    return $roles;
}

function dashboard_current_shift(PDO $pdo): ?array
{
    return dashboard_one(
        $pdo,
        'SELECT * FROM shifts WHERE start_time <= NOW() AND end_time >= NOW() ORDER BY start_time DESC, id DESC LIMIT 1'
    );
}

function dashboard_active_alarm(PDO $pdo): ?array
{
    if (!ensure_alarm_active_column($pdo)) {
        return null;
    }

    return dashboard_one(
        $pdo,
        'SELECT id, shift_id, location, severity, reason, time, active
         FROM alarm
         WHERE active = 1
         ORDER BY time DESC, id DESC
         LIMIT 1'
    );
}

function dashboard_user_can_end_alarm(PDO $pdo, ?array $alarm, int $userId, bool $isAdmin): bool
{
    if ($isAdmin) {
        return true;
    }

    $alarmId = (int)($alarm['id'] ?? 0);
    $shiftId = (int)($alarm['shift_id'] ?? 0);
    if ($userId <= 0 || $alarmId <= 0) {
        return false;
    }

    if ($shiftId > 0) {
        $shift = dashboard_one(
            $pdo,
            'SELECT leader_id, b_leader_id FROM shifts WHERE id = ? LIMIT 1',
            [$shiftId]
        );
        if (
            $shift
            && (
                (int)($shift['leader_id'] ?? 0) === $userId
                || (int)($shift['b_leader_id'] ?? 0) === $userId
            )
        ) {
            return true;
        }
    }

    if (dashboard_table_exists($pdo, 'alarm_delivery_state')) {
        $row = dashboard_one(
            $pdo,
            "SELECT role_key FROM alarm_delivery_state
             WHERE alarm_id = ? AND user_id = ? AND role_key = 'leader'
             LIMIT 1",
            [$alarmId, $userId]
        );
        return $row !== null;
    }

    return false;
}

function dashboard_names(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
    if (!$ids) {
        return [];
    }

    $rows = dashboard_query(
        $pdo,
        'SELECT id, username, name FROM users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
        $ids
    );

    $map = [];
    foreach ($rows as $row) {
        $id = (int)($row['id'] ?? 0);
        $map[$id] = trim((string)($row['name'] ?? '')) !== '' ? (string)$row['name'] : (string)($row['username'] ?? ('User #' . $id));
    }

    $names = [];
    foreach ($ids as $id) {
        $names[] = $map[$id] ?? ('User #' . $id);
    }

    return $names;
}

function dashboard_ensure_banner_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS dashboard_banners (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(80) NOT NULL,
            body TEXT NOT NULL,
            tone VARCHAR(20) NOT NULL DEFAULT 'info',
            created_at DATETIME NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    try {
        $pdo->exec("ALTER TABLE dashboard_banners MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT");
    } catch (Throwable $e) {
    }

    if (!dashboard_column_exists($pdo, 'dashboard_banners', 'created_at')) {
        try {
            $pdo->exec("ALTER TABLE dashboard_banners ADD COLUMN created_at DATETIME NULL AFTER tone");
            $pdo->exec("UPDATE dashboard_banners SET created_at = COALESCE(created_at, updated_at, NOW())");
        } catch (Throwable $e) {
        }
    }

    if (!dashboard_column_exists($pdo, 'dashboard_banners', 'updated_at')) {
        try {
            $pdo->exec("ALTER TABLE dashboard_banners ADD COLUMN updated_at DATETIME NULL AFTER created_at");
        } catch (Throwable $e) {
        }
    }
}

function dashboard_load_banners(PDO $pdo): array
{
    dashboard_ensure_banner_table($pdo);
    return dashboard_query(
        $pdo,
        'SELECT id, title, body, tone, created_at, updated_at
         FROM dashboard_banners
         ORDER BY COALESCE(updated_at, created_at) DESC, id DESC'
    );
}

function dashboard_normalise_banner_input(array $source): array
{
    $tone = (string)($source['tone'] ?? 'info');
    if (!in_array($tone, ['info', 'warning', 'danger'], true)) {
        $tone = 'info';
    }

    return [
        'id' => (int)($source['banner_id'] ?? $source['id'] ?? 0),
        'title' => substr(trim((string)($source['title'] ?? 'Aktuelles')), 0, 80) ?: 'Aktuelles',
        'body' => substr(trim((string)($source['body'] ?? '')), 0, 500) ?: 'Keine aktuelle Meldung.',
        'tone' => $tone,
    ];
}

function dashboard_save_banner(PDO $pdo, array $banner): bool
{
    try {
        dashboard_ensure_banner_table($pdo);
        if ((int)($banner['id'] ?? 0) > 0) {
            db_query(
                $pdo,
                "UPDATE dashboard_banners
                 SET title = :title, body = :body, tone = :tone, updated_at = NOW()
                 WHERE id = :id",
                [
                    'id' => (int)$banner['id'],
                    'title' => $banner['title'],
                    'body' => $banner['body'],
                    'tone' => $banner['tone'],
                ]
            );
        } else {
            db_query(
                $pdo,
                "INSERT INTO dashboard_banners (title, body, tone, created_at, updated_at)
                 VALUES (:title, :body, :tone, NOW(), NOW())",
                [
                    'title' => $banner['title'],
                    'body' => $banner['body'],
                    'tone' => $banner['tone'],
                ]
            );
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function dashboard_delete_banner(PDO $pdo, int $bannerId): bool
{
    try {
        dashboard_ensure_banner_table($pdo);
        db_query($pdo, 'DELETE FROM dashboard_banners WHERE id = ?', [$bannerId]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

$role = (int)($_SESSION['role'] ?? 0);
$userId = (int)($_SESSION['user_id'] ?? 0);
$isAdmin = $role >= 2;
$isSekretariat = $role === 0;
$messages = [];
$errors = [];
$noActiveShiftMessage = 'Die Alarmfunktion ist deaktiviert, da aktuell keine Schulsanitäter verfügbar sind.';
$noActiveShiftMessage2 = 'Bitte wenden Sie sich an das Sekretariat oder direkt an den Notruf (112).';

try {
    calendar_repeat_clone_due_weeks($pdo);
} catch (Throwable $e) {
}

$banners = dashboard_load_banners($pdo);
$hasAlarmTable = dashboard_table_exists($pdo, 'alarm');
$hasActiveColumn = $hasAlarmTable && ensure_alarm_active_column($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_banner') {
        if (!$isAdmin) {
            $errors[] = 'Nur Admins können das Banner bearbeiten.';
        } else {
            $banner = dashboard_normalise_banner_input($_POST);

            if (dashboard_save_banner($pdo, $banner)) {
                header('Location: ' . BASE_URL . '/dashboard/?banner_saved=1');
                exit();
            }

            $errors[] = 'Banner konnte nicht gespeichert werden.';
        }
    }

    if ($action === 'delete_banner') {
        if (!$isAdmin) {
            $errors[] = 'Nur Admins können Banner löschen.';
        } else {
            $bannerId = (int)($_POST['banner_id'] ?? 0);
            if ($bannerId > 0 && dashboard_delete_banner($pdo, $bannerId)) {
                header('Location: ' . BASE_URL . '/dashboard/?banner_deleted=1');
                exit();
            }

            $errors[] = 'Banner konnte nicht gelöscht werden.';
        }
    }

    if ($action === 'end_alarm') {
        $alarmId = (int)($_POST['alarm_id'] ?? 0);
        $alarm = $alarmId > 0 && $hasActiveColumn
            ? dashboard_one($pdo, 'SELECT id, shift_id FROM alarm WHERE id = ? AND active = 1 LIMIT 1', [$alarmId])
            : null;
        $canEndPostedAlarm = dashboard_user_can_end_alarm($pdo, $alarm, $userId, $isAdmin);

        if (!$hasActiveColumn) {
            $errors[] = 'Die Spalte active wurde in der alarm Tabelle nicht gefunden.';
        } elseif (!$alarm) {
            $errors[] = 'Aktiver Alarm wurde nicht gefunden.';
        } elseif (!$canEndPostedAlarm) {
            $errors[] = 'Nur Admins oder der Einsatzleiter dieser Schicht können den Einsatz beenden.';
        } else {
            dashboard_query($pdo, 'UPDATE alarm SET active = 0 WHERE active = 1');
            header('Location: ' . BASE_URL . '/dashboard/?alarm_closed=1');
            exit();
        }
    }
}

if (isset($_GET['banner_saved'])) {
    $messages[] = 'Banner gespeichert.';
}
if (isset($_GET['banner_deleted'])) {
    $messages[] = 'Banner gelöscht.';
}
if (isset($_GET['alarm_closed'])) {
    $messages[] = 'Einsatz wurde beendet.';
}

$currentUser = dashboard_one($pdo, 'SELECT username, name FROM users WHERE id = ?', [$userId]);
$displayName = trim((string)($currentUser['name'] ?? '')) !== '' ? (string)$currentUser['name'] : (string)($currentUser['username'] ?? 'Benutzer');
$currentShift = dashboard_current_shift($pdo);
$alarmAvailable = $currentShift !== null;
$activeIds = $currentShift ? dashboard_shift_active_ids($currentShift) : [];
$backupIds = $currentShift ? dashboard_shift_backup_ids($currentShift) : [];
$activeNames = dashboard_names($pdo, $activeIds);
$backupNames = dashboard_names($pdo, $backupIds);
$hasAbsencesTable = dashboard_table_exists($pdo, 'absences');
$absentRows = $hasAbsencesTable
    ? dashboard_query($pdo, 'SELECT user_id FROM absences WHERE DATE(starts_at) <= CURDATE() AND DATE(ends_at) >= CURDATE()')
    : [];
$absentIds = array_values(array_unique(array_filter(array_map(fn($row) => (int)($row['user_id'] ?? 0), $absentRows), fn($id) => $id > 0)));
$isAbsent = in_array($userId, $absentIds, true);
$ownActiveRoles = $currentShift ? dashboard_user_shift_roles($currentShift, $userId, false) : [];
$ownBackupRoles = $currentShift ? dashboard_user_shift_roles($currentShift, $userId, true) : [];
$stateClass = 'standby';
$stateLabel = 'Standby';
$stateDetail = 'Du bist gerade nicht im Dienst.';

if ($isAbsent) {
    $stateClass = 'absent';
    $stateLabel = 'Abwesend';
    $stateDetail = 'Du bist für heute abgemeldet.';
} elseif ($ownActiveRoles) {
    $stateClass = 'active';
    $stateLabel = 'Im Dienst';
    $stateDetail = implode(', ', $ownActiveRoles);
} elseif ($ownBackupRoles) {
    $stateClass = 'backup';
    $stateLabel = 'Backup';
    $stateDetail = implode(', ', $ownBackupRoles);
}

$medicRows = dashboard_query($pdo, 'SELECT id FROM users WHERE role = 1');
$medicIds = array_values(array_unique(array_filter(array_map(fn($row) => (int)($row['id'] ?? 0), $medicRows), fn($id) => $id > 0)));
$absentMedicIds = array_values(array_intersect($medicIds, $absentIds));
$activeMedicIds = array_values(array_diff(array_intersect($medicIds, $activeIds), $absentMedicIds));
$backupMedicIds = array_values(array_diff(array_intersect($medicIds, $backupIds), $absentMedicIds, $activeMedicIds));
$freeMedicIds = array_values(array_diff($medicIds, $absentMedicIds, $activeMedicIds, $backupMedicIds));
$standbyMedicIds = $freeMedicIds;

$activeAlarm = dashboard_active_alarm($pdo);
$canEndAlarm = $activeAlarm && dashboard_user_can_end_alarm($pdo, $activeAlarm, $userId, $isAdmin);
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
$GLOBALS['APP_STYLES_LOADED'] = true;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Dashboard</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <style>
        .dashboard-page {
            display: grid;
            gap: 20px;
        }

        .dashboard-topline {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
        }

        .role-pill {
            display: inline-flex;
            align-items: center;
            min-height: 34px;
            padding: 6px 11px;
            border-radius: 999px;
            background: var(--mint-soft);
            color: var(--mint-dark);
            font-weight: 700;
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: minmax(320px, 0.85fr) minmax(520px, 1.35fr);
            gap: 18px;
        }

        .dashboard-grid.admin-grid {
            grid-template-columns: minmax(380px, 0.9fr) minmax(520px, 1.1fr);
        }

        .tile {
            min-width: 0;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: var(--panel);
            box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
            padding: 24px;
        }

        .tile h2 {
            margin-bottom: 10px;
            font-size: 24px;
        }

        .tile-large {
            min-height: 310px;
        }

        .active-alarm-tile {
            border-color: #f3aca5;
            border-left: 8px solid var(--red);
            background: var(--red-soft);
        }

        .no-alarm-tile {
            border-left: 8px solid var(--mint);
        }

        .alarm-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 18px;
            align-items: start;
        }

        .alarm-title {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .severity-chip {
            display: inline-flex;
            min-height: 32px;
            align-items: center;
            padding: 6px 10px;
            border-radius: 999px;
            background: var(--red);
            color: #fff;
            font-weight: 700;
        }

        .fact-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-top: 18px;
        }

        .fact {
            min-width: 0;
            border: 1px solid rgba(16, 24, 40, 0.1);
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.76);
            padding: 14px;
        }

        .fact span {
            display: block;
            margin-bottom: 5px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .fact strong {
            display: block;
            overflow-wrap: anywhere;
            font-size: 18px;
        }

        .state-card {
            display: grid;
            gap: 18px;
        }

        .state-badge {
            display: grid;
            place-items: center;
            min-height: 180px;
            border-radius: 8px;
            color: #fff;
            text-align: center;
            padding: 20px;
        }

        .state-badge strong {
            display: block;
            font-size: 42px;
            line-height: 1;
        }

        .state-badge span {
            display: block;
            margin-top: 10px;
            font-size: 18px;
            font-weight: 700;
        }

        .state-badge.active {
            background: #18794e;
        }

        .state-badge.standby {
            background: #4b5563;
        }

        .state-badge.backup {
            background: #2856b8;
        }

        .state-badge.absent {
            background: #b42318;
        }

        .state-counts {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }

        .state-count {
            border-radius: 8px;
            padding: 18px;
            color: #fff;
            min-height: 142px;
        }

        .state-count strong {
            display: block;
            margin-top: 8px;
            font-size: 42px;
            line-height: 1;
        }

        .state-count span {
            font-weight: 700;
        }

        .state-count.active {
            background: #18794e;
        }

        .state-count.standby {
            background: #4b5563;
        }

        .state-count.backup {
            background: #2856b8;
        }

        .state-count.absent {
            background: #b42318;
        }

        .name-list {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 14px;
        }

        .name-chip {
            display: inline-flex;
            align-items: center;
            min-height: 30px;
            padding: 5px 9px;
            border-radius: 999px;
            background: var(--blue-soft);
            color: var(--blue);
            font-size: 13px;
            font-weight: 700;
        }

        .dashboard-alarm-buttons {
            grid-template-columns: repeat(3, minmax(150px, 1fr));
            gap: 14px;
            margin-top: 18px;
        }

        .dashboard-alarm-buttons .alarm-trigger {
            min-height: 150px;
        }

        .banner-tile {
            display: grid;
            gap: 16px;
        }

        .banner-head {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 14px;
        }

        .banner-head p {
            margin: 6px 0 0;
        }

        .banner-list {
            display: grid;
            gap: 12px;
        }

        .banner-display {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 14px;
            align-items: start;
            border-left: 8px solid var(--blue);
            border-radius: 8px;
            background: var(--panel-soft);
            padding: 16px;
            min-height: 0;
        }

        .banner-display.warning {
            border-left-color: var(--amber);
        }

        .banner-display.danger {
            border-left-color: var(--red);
        }

        .banner-display strong {
            display: block;
            margin-bottom: 8px;
            font-size: 24px;
        }

        .banner-display p {
            margin: 0 0 8px;
            font-size: 16px;
        }

        .banner-edit {
            min-width: min(380px, 100%);
        }

        .banner-edit summary {
            cursor: pointer;
            color: var(--mint-dark);
            font-weight: 700;
        }

        .banner-edit form {
            margin-top: 12px;
        }

        .banner-create-form {
            border-top: 1px solid var(--line);
            padding-top: 16px;
        }

        .banner-create-form h3 {
            margin-bottom: 12px;
        }

        .banner-editor-grid {
            display: grid;
            grid-template-columns: minmax(160px, 0.6fr) minmax(220px, 1fr) minmax(160px, 0.5fr);
            gap: 12px;
        }

        .banner-editor-grid .form-group {
            margin-bottom: 0;
        }

        @media (max-width: 1180px) {
            .dashboard-grid,
            .dashboard-grid.admin-grid,
            .fact-grid,
            .state-counts,
            .banner-display,
            .banner-editor-grid {
                grid-template-columns: 1fr 1fr;
            }

            .alarm-layout {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 720px) {
            .dashboard-topline,
            .dashboard-grid,
            .dashboard-grid.admin-grid,
            .fact-grid,
            .state-counts,
            .banner-display,
            .banner-editor-grid,
            .dashboard-alarm-buttons {
                grid-template-columns: 1fr;
                display: grid;
            }

            .tile {
                padding: 18px;
            }

            .state-badge strong,
            .state-count strong {
                font-size: 34px;
            }
        }
    </style>
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page dashboard-page">
    <div class="dashboard-topline">
        <div>
            <h1>Dashboard</h1>
            <p class="muted">Willkommen, <?= h($displayName) ?>.</p>
        </div>
        <div>
            <span class="role-pill"><?= h($isAdmin ? 'Admin' : ($isSekretariat ? 'Sekretariat' : 'Sanitäter')) ?></span>
            <p class="muted"><?= h((new DateTime())->format('d.m.Y H:i')) ?></p>
        </div>
    </div>

    <?php foreach ($errors as $error): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endforeach; ?>
    <?php foreach ($messages as $message): ?>
        <div class="message"><?= h($message) ?></div>
    <?php endforeach; ?>
    <?php if ($activeAlarm): ?>
        <section class="tile active-alarm-tile" aria-labelledby="active-alarm-title">
            <div class="alarm-layout">
                <div>
                    <div class="alarm-title">
                        <h2 id="active-alarm-title">Aktiver Alarm #<?= h($activeAlarm['id']) ?></h2>
                        <span class="severity-chip">Stufe <?= h($severityLabels[(int)($activeAlarm['severity'] ?? 0)] ?? ($activeAlarm['severity'] ?? '-')) ?></span>
                    </div>
                    <p class="muted">Dieser Einsatz ist gerade offen.</p>
                </div>
                <?php if ($canEndAlarm): ?>
                    <form method="POST" onsubmit="return confirm('Einsatz wirklich beenden?');">
                        <input type="hidden" name="action" value="end_alarm">
                        <input type="hidden" name="alarm_id" value="<?= h($activeAlarm['id']) ?>">
                        <button class="danger" type="submit">Einsatz beenden</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="fact-grid">
                <div class="fact"><span>Ort</span><strong><?= h($activeAlarm['location'] ?: 'Noch offen') ?></strong></div>
                <div class="fact"><span>Verletzungsart</span><strong><?= h($activeAlarm['reason'] ?: 'Noch offen') ?></strong></div>
                <div class="fact"><span>Zeit</span><strong><?= h(dashboard_format_dt((string)($activeAlarm['time'] ?? ''))) ?></strong></div>
                <div class="fact"><span>Schicht</span><strong><?= h(!empty($activeAlarm['shift_id']) ? '#' . $activeAlarm['shift_id'] : '-') ?></strong></div>
            </div>
        </section>
    <?php else: ?>
        <section class="tile no-alarm-tile">
            <h2>Alles ruhig</h2>
            <p class="muted">Aktuell ist kein Einsatz offen.</p>
        </section>
    <?php endif; ?>

    <section class="dashboard-grid <?= ($isAdmin || $isSekretariat) ? 'admin-grid' : '' ?>">
        <article class="tile tile-large state-card">
            <?php if ($isAdmin || $isSekretariat): ?>
                <div>
                    <h2>Status der Sanitäter</h2>
                    <p class="muted">
                        <?= $currentShift
                            ? 'Aktuelle Schicht #' . h($currentShift['id'] ?? '-') . ', ' . h(dashboard_format_dt((string)$currentShift['start_time'], 'H:i')) . ' - ' . h(dashboard_format_dt((string)$currentShift['end_time'], 'H:i'))
                            : 'Gerade läuft keine Schicht.' ?>
                    </p>
                </div>
                <div class="state-counts">
                    <div class="state-count active"><span>Im Dienst</span><strong><?= h(count($activeMedicIds)) ?></strong></div>
                    <div class="state-count backup"><span>Backup</span><strong><?= h(count($backupMedicIds)) ?></strong></div>
                    <div class="state-count standby"><span>Standby</span><strong><?= h(count($standbyMedicIds)) ?></strong></div>
                    <div class="state-count absent"><span>Abwesend</span><strong><?= h(count($absentMedicIds)) ?></strong></div>
                </div>
                <div>
                    <p class="muted">Im Dienst</p>
                    <div class="name-list">
                        <?php foreach (array_slice(dashboard_names($pdo, $activeMedicIds), 0, 10) as $name): ?>
                            <span class="name-chip"><?= h($name) ?></span>
                        <?php endforeach; ?>
                        <?php if (!$activeMedicIds): ?><span class="name-chip">Niemand</span><?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div>
                    <h2>Dein Status</h2>
                    <p class="muted">
                        <?= $currentShift
                            ? 'Aktuelle Schicht #' . h($currentShift['id'] ?? '-') . ', ' . h(dashboard_format_dt((string)$currentShift['start_time'], 'H:i')) . ' - ' . h(dashboard_format_dt((string)$currentShift['end_time'], 'H:i'))
                            : 'Gerade läuft keine Schicht.' ?>
                    </p>
                </div>
                <div class="state-badge <?= h($stateClass) ?>">
                    <div>
                        <strong><?= h($stateLabel) ?></strong>
                        <span><?= h($stateDetail) ?></span>
                    </div>
                </div>
            <?php endif; ?>
        </article>

        <article class="tile tile-large">
            <h2>Alarm auslösen</h2>
            <p class="muted">
                <?= $alarmAvailable
                    ? 'Erster Klick öffnet die Schutzhaube, zweiter Klick löst aus und führt zur Alarmseite.'
                    : 'Deaktiviert' ?>
            </p>
            <div class="alarm-buttons dashboard-alarm-buttons<?= $alarmAvailable ? '' : ' alarm-buttons-unavailable' ?>">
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
                    <form method="POST" action="<?= BASE_URL ?>/alarm/" class="alarm-form">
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
        </article>
    </section>

    <section class="tile banner-tile">
        <div class="banner-head">
            <div>
                <h2>Mitteilungen</h2>
                <p class="muted">Aktuelle Hinweise für das Dashboard.</p>
            </div>
        </div>

        <?php if (empty($banners)): ?>
            <p class="muted">Keine Mitteilungen vorhanden.</p>
        <?php else: ?>
            <div class="banner-list">
                <?php foreach ($banners as $banner): ?>
                    <article class="banner-display <?= h($banner['tone']) ?>">
                        <div class="banner-copy">
                            <strong><?= h($banner['title']) ?></strong>
                            <p><?= h($banner['body']) ?></p>
                            <?php if (!empty($banner['updated_at'])): ?>
                                <span class="muted">Aktualisiert: <?= h(dashboard_format_dt((string)$banner['updated_at'])) ?></span>
                            <?php endif; ?>
                        </div>

                        <?php if ($isAdmin): ?>
                            <details class="banner-edit">
                                <summary>Bearbeiten</summary>
                                <form method="POST">
                                    <input type="hidden" name="action" value="save_banner">
                                    <input type="hidden" name="banner_id" value="<?= h($banner['id']) ?>">
                                    <div class="banner-editor-grid">
                                        <div class="form-group">
                                            <label for="banner-title-<?= h($banner['id']) ?>">Titel</label>
                                            <input id="banner-title-<?= h($banner['id']) ?>" name="title" maxlength="80" value="<?= h($banner['title']) ?>">
                                        </div>
                                        <div class="form-group">
                                            <label for="banner-body-<?= h($banner['id']) ?>">Meldung</label>
                                            <textarea id="banner-body-<?= h($banner['id']) ?>" name="body" rows="3" maxlength="500"><?= h($banner['body']) ?></textarea>
                                        </div>
                                        <div class="form-group">
                                            <label for="banner-tone-<?= h($banner['id']) ?>">Typ</label>
                                            <select id="banner-tone-<?= h($banner['id']) ?>" name="tone">
                                                <option value="info" <?= $banner['tone'] === 'info' ? 'selected' : '' ?>>Info</option>
                                                <option value="warning" <?= $banner['tone'] === 'warning' ? 'selected' : '' ?>>Wichtig</option>
                                                <option value="danger" <?= $banner['tone'] === 'danger' ? 'selected' : '' ?>>Alarm</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="inline-actions">
                                        <button type="submit">Speichern</button>
                                    </div>
                                </form>
                                <form method="POST" onsubmit="return confirm('Diese Mitteilung löschen?');">
                                    <input type="hidden" name="action" value="delete_banner">
                                    <input type="hidden" name="banner_id" value="<?= h($banner['id']) ?>">
                                    <button class="danger" type="submit">Entfernen</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($isAdmin): ?>
            <form method="POST" class="banner-create-form">
                <input type="hidden" name="action" value="save_banner">
                <h3>Neue Mitteilung</h3>
                <div class="banner-editor-grid">
                    <div class="form-group">
                        <label for="banner-title-new">Titel</label>
                        <input id="banner-title-new" name="title" maxlength="80" placeholder="Titel">
                    </div>
                    <div class="form-group">
                        <label for="banner-body-new">Meldung</label>
                        <textarea id="banner-body-new" name="body" rows="3" maxlength="500" placeholder="Mitteilung schreiben"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="banner-tone-new">Typ</label>
                        <select id="banner-tone-new" name="tone">
                            <option value="info">Info</option>
                            <option value="warning">Wichtig</option>
                            <option value="danger">Alarm</option>
                        </select>
                    </div>
                </div>
                <div class="inline-actions">
                    <button type="submit">Mitteilung erstellen</button>
                </div>
            </form>
        <?php endif; ?>
    </section>
</main>

<script>
document.querySelectorAll('.alarm-form').forEach((form) => {
    const button = form.querySelector('.alarm-trigger');
    const state = form.querySelector('.alarm-state');
    const glass = form.querySelector('.alarm-svg-glass');

    if (!button || !state || !glass) {
        return;
    }

    if (button.disabled) {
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
                    const armedForm = armedButton.closest('.alarm-form');
                    const armedState = armedForm ? armedForm.querySelector('.alarm-state') : null;
                    const armedGlass = armedForm ? armedForm.querySelector('.alarm-svg-glass') : null;
                    armedButton.classList.remove('is-armed');
                    if (armedState && armedGlass) {
                        armedState.textContent = armedState.dataset.closed;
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
        }
    });
});
</script>
</body>
</html>
