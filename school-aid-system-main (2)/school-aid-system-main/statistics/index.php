<?php

declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/csv_import.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login/');
    exit();
}

if ((int)($_SESSION['role'] ?? -1) < 2) {
    header('Location: ' . BASE_URL . '/dashboard/');
    exit();
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function safeQuery(PDO $pdo, string $sql, array $params = []): array
{
    return db_query($pdo, $sql, $params);
}

function decode_id_list($json): array
{
    $decoded = json_decode((string)($json ?? '[]'), true);
    if (!is_array($decoded)) {
        return [];
    }

    return array_values(array_filter(array_map('intval', $decoded), fn($id) => $id > 0));
}

function dt(?string $value, string $format = 'd.m.Y H:i'): string
{
    if (empty($value)) {
        return '-';
    }

    try {
        return (new DateTime($value))->format($format);
    } catch (Exception $e) {
        return (string)$value;
    }
}

function duration_hours(?string $start, ?string $end): ?float
{
    if (empty($start) || empty($end)) {
        return null;
    }

    try {
        $seconds = (new DateTime($end))->getTimestamp() - (new DateTime($start))->getTimestamp();
        return max(0, round($seconds / 3600, 1));
    } catch (Exception $e) {
        return null;
    }
}

function school_year(?string $value): string
{
    if (empty($value)) {
        return '-';
    }

    try {
        $date = new DateTime($value);
        $year = (int)$date->format('Y');
        $month = (int)$date->format('n');
        $start = $month >= 8 ? $year : $year - 1;
        return $start . '/' . ($start + 1);
    } catch (Exception $e) {
        return '-';
    }
}

function percentage(int $value, int $total): float
{
    return $total > 0 ? round(($value / $total) * 100, 1) : 0.0;
}

function bump(array &$target, $key, int $amount = 1): void
{
    $key = (string)($key === '' || $key === null ? '-' : $key);
    $target[$key] = ($target[$key] ?? 0) + $amount;
}

function names_from_ids(array $ids, array $usersById): string
{
    $names = [];
    foreach ($ids as $id) {
        $names[] = $usersById[$id]['name'] ?? ('User #' . $id);
    }

    return $names ? implode(', ', $names) : '-';
}

function tracked_user_ids(array $ids, array $usersById): array
{
    $filtered = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0 && isset($usersById[$id])) {
            $filtered[] = $id;
        }
    }

    return $filtered;
}

function bar_list(array $items, int $maxItems = 8, string $sort = 'desc'): string
{
    if ($sort === 'asc') {
        asort($items);
    } else {
        arsort($items);
    }
    $items = array_slice($items, 0, $maxItems, true);
    $max = max($items ?: [0]);
    $html = '';

    foreach ($items as $label => $value) {
        $numericValue = (float)$value;
        $width = ($max > 0 && $numericValue > 0) ? max(4, (int)round(($numericValue / $max) * 100)) : 0;
        $html .= '<div class="bar-row">';
        $html .= '<div class="bar-label">' . h($label) . '</div>';
        $html .= '<div class="bar-track"><span style="width:' . $width . '%"></span></div>';
        $html .= '<div class="bar-value">' . h($value) . '</div>';
        $html .= '</div>';
    }

    return $html !== '' ? $html : '<p class="muted">Keine Daten vorhanden.</p>';
}

function export_csv(string $filename, array $rows): void
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    if (!empty($rows)) {
        fputcsv($out, array_keys($rows[0]), ';');
        foreach ($rows as $row) {
            fputcsv($out, $row, ';');
        }
    }
    fclose($out);
    exit();
}

if (isset($_GET['export'])) {
    $export = (string)$_GET['export'];
    $exports = [
        'alarms' => [
            'filename' => 'statistik-alarme.csv',
            'sql' => "SELECT id, shift_id, location, severity, reason, time FROM alarm ORDER BY time DESC, id DESC",
        ],
        'users' => [
            'filename' => 'statistik-benutzer.csv',
            'sql' => "SELECT id, username, name, email, gender, role, tags, class FROM users ORDER BY role DESC, name, username",
        ],
        'shifts' => [
            'filename' => 'statistik-schichten.csv',
            'sql' => "SELECT id, leader_id, protocol_id, backpack_id, medics, start_time, end_time, b_leader_id, b_protocol_id, b_backpack_id, b_medics FROM shifts ORDER BY start_time DESC",
        ],
        'absences' => [
            'filename' => 'statistik-abwesenheiten.csv',
            'sql' => "SELECT id, user_id, shifts, starts_at, ends_at, reason, created_at FROM absences ORDER BY starts_at DESC, created_at DESC",
        ],
    ];

    if (isset($exports[$export])) {
        export_csv($exports[$export]['filename'], safeQuery($pdo, $exports[$export]['sql']));
    }
}

$success_message = '';
$error_message = '';

$users = safeQuery($pdo, "SELECT id, username, name, email, gender, role, tags, class FROM users ORDER BY role DESC, name, username");
$tags = safeQuery($pdo, "SELECT id, name, color, description FROM tags ORDER BY name");
$shifts = safeQuery($pdo, "SELECT id, leader_id, protocol_id, backpack_id, medics, start_time, end_time, b_leader_id, b_protocol_id, b_backpack_id, b_medics FROM shifts ORDER BY start_time DESC");
$alarms = safeQuery($pdo, "SELECT id, shift_id, location, severity, reason, time FROM alarm ORDER BY time DESC, id DESC");
$absences = safeQuery($pdo, "SELECT id, user_id, shifts, starts_at, ends_at, reason, created_at FROM absences ORDER BY starts_at DESC, created_at DESC");
$notifications = safeQuery($pdo, "SELECT id, user_id, shift_id, message, is_read, created_at FROM absence_notifications ORDER BY created_at DESC");

$roleLabels = [
    1 => 'Sanitäter',
    2 => 'Sekretariat',
    0 => 'Admin',
];

$usersById = [];
$trackedUsersById = [];
$tagMap = [];
$tagColorsByName = [];
$roleCounts = [];
$tagCounts = [];
$genderCounts = ['Männlich' => 0, 'Weiblich' => 0, 'Unbekannt' => 0];

foreach ($tags as $tag) {
    $tagMap[(int)$tag['id']] = $tag;
    $tagColorsByName[(string)$tag['name']] = '#' . (preg_replace('/[^0-9a-fA-F]/', '', (string)($tag['color'] ?? '')) ?: '98a2b3');
}

foreach ($users as &$user) {
    $user['tag_ids'] = decode_id_list($user['tags']);
    $user['tag_names'] = [];
    $isTrackedUser = (int)($user['role'] ?? -1) === 1;

    foreach ($user['tag_ids'] as $tagId) {
        $name = $tagMap[$tagId]['name'] ?? ('Tag #' . $tagId);
        $user['tag_names'][] = $name;
        if ($isTrackedUser) {
            bump($tagCounts, $name);
        }
    }

    $roleName = $roleLabels[(int)($user['role'] ?? -1)] ?? ('Rolle ' . ($user['role'] ?? '-'));
    $user['role_name'] = $roleName;
    bump($roleCounts, $roleName);

    if ((string)($user['gender'] ?? '') === '1') {
        $genderCounts['Männlich']++;
    } elseif ((string)($user['gender'] ?? '') === '0') {
        $genderCounts['Weiblich']++;
    } else {
        $genderCounts['Unbekannt']++;
    }

    $usersById[(int)$user['id']] = $user;
    if ($isTrackedUser) {
        $trackedUsersById[(int)$user['id']] = $user;
    }
}
unset($user);

$shiftById = [];
$shiftUse = [];
$primaryShiftUse = [];
$backupShiftUse = [];
$assignmentRoleUse = [];
$shiftByMonth = [];
$shiftCoverageCounts = [];
$totalShiftHours = 0.0;

foreach ($usersById as $id => $user) {
    $shiftUse[$id] = 0;
    $primaryShiftUse[$id] = 0;
    $backupShiftUse[$id] = 0;
}

foreach ($shifts as &$shift) {
    $shift['medic_ids'] = decode_id_list($shift['medics']);
    $shift['backup_medic_ids'] = decode_id_list($shift['b_medics']);
    $shift['primary_ids'] = tracked_user_ids(array_filter(array_merge(
        [(int)($shift['leader_id'] ?? 0), (int)($shift['backpack_id'] ?? 0), (int)($shift['protocol_id'] ?? 0)],
        $shift['medic_ids']
    )), $trackedUsersById);
    $shift['backup_ids'] = tracked_user_ids(array_filter(array_merge(
        [(int)($shift['b_leader_id'] ?? 0), (int)($shift['b_backpack_id'] ?? 0), (int)($shift['b_protocol_id'] ?? 0)],
        $shift['backup_medic_ids']
    )), $trackedUsersById);
    $shift['all_ids'] = array_values(array_unique(array_merge($shift['primary_ids'], $shift['backup_ids'])));
    $shift['primary_names'] = names_from_ids($shift['primary_ids'], $trackedUsersById);
    $shift['backup_names'] = names_from_ids($shift['backup_ids'], $trackedUsersById);
    $shift['all_names'] = names_from_ids($shift['all_ids'], $trackedUsersById);
    $shift['hours'] = duration_hours($shift['start_time'], $shift['end_time']);
    $shift['coverage'] = count($shift['primary_ids']);
    $shift['backup_coverage'] = count($shift['backup_ids']);

    if ($shift['hours'] !== null) {
        $totalShiftHours += $shift['hours'];
    }

    if (!empty($shift['start_time'])) {
        bump($shiftByMonth, dt($shift['start_time'], 'Y-m'));
    }

    bump($shiftCoverageCounts, (string)$shift['coverage']);

    foreach ($shift['primary_ids'] as $uid) {
        if (!isset($shiftUse[$uid])) {
            $shiftUse[$uid] = 0;
            $primaryShiftUse[$uid] = 0;
            $backupShiftUse[$uid] = 0;
        }
        $shiftUse[$uid]++;
        $primaryShiftUse[$uid]++;
    }

    foreach ($shift['backup_ids'] as $uid) {
        if (!isset($shiftUse[$uid])) {
            $shiftUse[$uid] = 0;
            $primaryShiftUse[$uid] = 0;
            $backupShiftUse[$uid] = 0;
        }
        $shiftUse[$uid]++;
        $backupShiftUse[$uid]++;
    }

    foreach ([
        'Einsatzleiter' => in_array((int)($shift['leader_id'] ?? 0), $shift['primary_ids'], true) ? 1 : 0,
        'Rucksack' => in_array((int)($shift['backpack_id'] ?? 0), $shift['primary_ids'], true) ? 1 : 0,
        'Protokoll' => in_array((int)($shift['protocol_id'] ?? 0), $shift['primary_ids'], true) ? 1 : 0,
        'Sanitäter' => count(tracked_user_ids($shift['medic_ids'], $trackedUsersById)),
        'B-Einsatzleiter' => in_array((int)($shift['b_leader_id'] ?? 0), $shift['backup_ids'], true) ? 1 : 0,
        'B-Rucksack' => in_array((int)($shift['b_backpack_id'] ?? 0), $shift['backup_ids'], true) ? 1 : 0,
        'B-Protokoll' => in_array((int)($shift['b_protocol_id'] ?? 0), $shift['backup_ids'], true) ? 1 : 0,
        'B-Sanitäter' => count(tracked_user_ids($shift['backup_medic_ids'], $trackedUsersById)),
    ] as $label => $value) {
        if ((int)$value > 0) {
            bump($assignmentRoleUse, $label, is_string($label) && str_contains($label, 'Sanitäter') ? (int)$value : 1);
        }
    }

    $shiftById[(int)$shift['id']] = $shift;
}
unset($shift);

$alarmBySeverity = [];
$alarmByLocation = [];
$alarmByReason = [];
$alarmByDay = [];
$alarmByHour = [];
$alarmBySchoolYear = [];
$alarmShiftCoverage = [];
$alarmAbsenceOverlaps = [];

foreach ($alarms as &$alarm) {
    $alarm['shift'] = $shiftById[(int)($alarm['shift_id'] ?? 0)] ?? null;
    $alarm['shift_people'] = $alarm['shift'] ? $alarm['shift']['all_names'] : '-';
    $alarm['shift_start'] = $alarm['shift']['start_time'] ?? null;
    $alarm['shift_end'] = $alarm['shift']['end_time'] ?? null;
    $alarm['weekday'] = dt($alarm['time'], 'D');

    bump($alarmBySeverity, (string)($alarm['severity'] ?? '-'));
    bump($alarmByLocation, trim((string)($alarm['location'] ?? '')) !== '' ? $alarm['location'] : '-');
    bump($alarmByReason, trim((string)($alarm['reason'] ?? '')) !== '' ? $alarm['reason'] : '-');

    if (!empty($alarm['time'])) {
        bump($alarmByDay, dt($alarm['time'], 'Y-m-d'));
        bump($alarmByHour, dt($alarm['time'], 'H') . ':00');
        bump($alarmBySchoolYear, school_year($alarm['time']));
    }

    if ($alarm['shift']) {
        bump($alarmShiftCoverage, (string)count($alarm['shift']['primary_ids']));
    }
}
unset($alarm);

$absenceCounts = [];
$absenceHours = [];
$absenceReasonCounts = [];
$absenceShiftCounts = [];

foreach ($usersById as $id => $user) {
    $absenceCounts[$id] = 0;
    $absenceHours[$id] = 0.0;
}

$trackedAbsences = [];
foreach ($absences as $absence) {
    $uid = (int)($absence['user_id'] ?? 0);
    if (!isset($trackedUsersById[$uid])) {
        continue;
    }

    $absence['shift_ids'] = decode_id_list($absence['shifts']);
    $absence['user_name'] = $usersById[$uid]['name'] ?? ('User #' . $uid);
    $absence['hours'] = duration_hours($absence['starts_at'], $absence['ends_at']);
    $absence['shift_count'] = count($absence['shift_ids']);

    if ($uid > 0) {
        $absenceCounts[$uid] = ($absenceCounts[$uid] ?? 0) + 1;
        $absenceHours[$uid] = ($absenceHours[$uid] ?? 0) + (float)($absence['hours'] ?? 0);
    }

    bump($absenceReasonCounts, trim((string)($absence['reason'] ?? '')) !== '' ? $absence['reason'] : '-');
    bump($absenceShiftCounts, (string)$absence['shift_count']);
    $trackedAbsences[] = $absence;
}
$absences = $trackedAbsences;

foreach ($alarms as &$alarm) {
    $overlaps = [];
    if (!empty($alarm['time']) && $alarm['shift']) {
        $alarmTime = strtotime((string)$alarm['time']);
        foreach ($absences as $absence) {
            $uid = (int)($absence['user_id'] ?? 0);
            if (!in_array($uid, $alarm['shift']['all_ids'], true)) {
                continue;
            }

            $start = !empty($absence['starts_at']) ? strtotime((string)$absence['starts_at']) : null;
            $end = !empty($absence['ends_at']) ? strtotime((string)$absence['ends_at']) : null;
            $shiftMatch = empty($absence['shift_ids']) || in_array((int)$alarm['shift_id'], $absence['shift_ids'], true);
            $timeMatch = ($start === null || $alarmTime >= $start) && ($end === null || $alarmTime <= $end);

            if ($shiftMatch && $timeMatch) {
                $overlaps[] = $absence['user_name'];
            }
        }
    }
    $alarm['absence_overlap'] = $overlaps ? implode(', ', array_unique($overlaps)) : '-';
    if ($overlaps) {
        $alarmAbsenceOverlaps[$alarm['id']] = $overlaps;
    }
}
unset($alarm);

$namedShiftUse = [];
$namedPrimaryUse = [];
$namedBackupUse = [];
$namedAbsenceCounts = [];
$namedAbsenceHours = [];

foreach ($trackedUsersById as $id => $user) {
    $name = $user['name'] ?: $user['username'] ?: ('User #' . $id);
    $namedShiftUse[$name] = $shiftUse[$id] ?? 0;
    $namedPrimaryUse[$name] = $primaryShiftUse[$id] ?? 0;
    $namedBackupUse[$name] = $backupShiftUse[$id] ?? 0;
    $namedAbsenceCounts[$name] = $absenceCounts[$id] ?? 0;
    $namedAbsenceHours[$name] = round($absenceHours[$id] ?? 0, 1);
}

$mostUsed = $namedShiftUse;
arsort($mostUsed);
$leastUsed = $namedShiftUse;
asort($leastUsed);
$mostAbsent = $namedAbsenceCounts;
arsort($mostAbsent);

$totalAlarms = count($alarms);
$totalShifts = count($shifts);
$totalUsers = count($users);
$schoolYearCount = max(1, count(array_filter($alarmBySchoolYear, fn($count, $year) => $year !== '-' && $count > 0, ARRAY_FILTER_USE_BOTH)));
$avgAlarmsPerSchoolYear = $totalAlarms > 0 ? round($totalAlarms / $schoolYearCount, 2) : 0;
$avgShiftHours = $totalShifts > 0 ? round($totalShiftHours / $totalShifts, 1) : 0;
$unreadNotifications = count(array_filter(
    $notifications,
    fn($n) => (int)($n['is_read'] ?? 0) === 0 && isset($trackedUsersById[(int)($n['user_id'] ?? 0)])
));
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Statistik</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f5f7fb;
            --panel: #ffffff;
            --line: #d8dee9;
            --text: #172033;
            --muted: #667085;
            --blue: #0058bc;
            --green: #18794e;
            --red: #b42318;
            --orange: #b54708;
        }

        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: Arial, Helvetica, sans-serif;
            font-size: 15px;
        }

        main {
            width: min(1480px, calc(100% - 28px));
            margin: 24px auto 44px;
        }

        h1, h2, h3 { margin: 0; }
        h1 { font-size: 30px; }
        h2 { font-size: 20px; margin-bottom: 14px; }
        h3 { font-size: 16px; margin-bottom: 10px; }

        .page-head {
            display: flex;
            justify-content: space-between;
            align-items: end;
            gap: 16px;
            margin-bottom: 18px;
        }

        .muted { color: var(--muted); }

        .grid {
            display: grid;
            gap: 14px;
        }

        .kpis { grid-template-columns: repeat(6, minmax(140px, 1fr)); }
        .two { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .three { grid-template-columns: repeat(3, minmax(0, 1fr)); }

        .panel, .kpi {
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: 8px;
            padding: 16px;
            box-shadow: 0 1px 2px rgba(16, 24, 40, 0.04);
        }

        .kpi strong {
            display: block;
            margin-top: 8px;
            font-size: 28px;
        }

        .kpi span {
            color: var(--muted);
            font-size: 13px;
        }

        .section { margin-top: 18px; }

        .tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin: 18px 0;
            padding: 6px;
            background: #e9eef7;
            border: 1px solid var(--line);
            border-radius: 8px;
        }

        .tab-button {
            border: 0;
            border-radius: 6px;
            padding: 9px 12px;
            background: transparent;
            color: #344054;
            font: inherit;
            cursor: pointer;
        }

        .tab-button.active {
            background: #ffffff;
            color: var(--blue);
            box-shadow: 0 1px 2px rgba(16, 24, 40, 0.08);
        }

        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        .bar-row {
            display: grid;
            grid-template-columns: minmax(120px, 1fr) 2fr 50px;
            gap: 10px;
            align-items: center;
            margin: 8px 0;
        }

        .bar-label {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .bar-track {
            height: 11px;
            background: #eef2f7;
            border-radius: 999px;
            overflow: hidden;
        }

        .bar-track span {
            display: block;
            height: 100%;
            background: var(--blue);
            border-radius: 999px;
        }

        .bar-value {
            text-align: right;
            font-variant-numeric: tabular-nums;
        }

        .toolbar {
            display: grid;
            grid-template-columns: minmax(180px, 1.4fr) repeat(4, minmax(130px, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }

        input, select {
            width: 100%;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 9px 10px;
            font: inherit;
            background: #fff;
            color: var(--text);
        }

        .table-wrap {
            overflow: auto;
            border: 1px solid var(--line);
            border-radius: 8px;
            background: #fff;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 920px;
        }

        th, td {
            padding: 10px 12px;
            border-bottom: 1px solid #edf1f7;
            text-align: left;
            vertical-align: top;
        }

        th {
            position: sticky;
            top: 0;
            z-index: 1;
            background: #f8fafc;
            color: #344054;
            font-size: 13px;
        }

        th.sortable {
            cursor: pointer;
            user-select: none;
            white-space: nowrap;
        }

        th.sortable:hover {
            background: #eef4ff;
        }

        th.sorted {
            color: var(--blue);
            font-weight: 700;
        }

        .sort-arrow {
            display: inline-block;
            margin-left: 6px;
            color: var(--blue);
            font-size: 11px;
        }

        tr:last-child td { border-bottom: none; }
        tbody tr:hover { background: #f9fbff; }

        .pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin: 0 4px 4px 0;
            padding: 4px 7px;
            border-radius: 999px;
            background: #eef2f7;
            color: #344054;
            font-size: 12px;
            white-space: nowrap;
        }

        .tag-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #98a2b3;
        }

        .note {
            border-left: 4px solid var(--orange);
            background: #fff7ed;
            padding: 12px 14px;
            border-radius: 6px;
        }

        .compact-import {
            padding: 0;
        }

        .compact-import summary {
            cursor: pointer;
            padding: 12px 14px;
            color: var(--blue);
            font-weight: 700;
        }

        .compact-import p,
        .export-actions {
            margin: 0 14px 14px;
        }

        .export-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        @media (max-width: 1050px) {
            .kpis, .two, .three { grid-template-columns: 1fr; }
            .toolbar { grid-template-columns: 1fr 1fr; }
            .page-head { display: block; }
        }

        @media (max-width: 640px) {
            main { width: calc(100% - 18px); margin-top: 14px; }
            .toolbar { grid-template-columns: 1fr; }
            h1 { font-size: 24px; }
        }
    </style>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
    <?php $GLOBALS['APP_STYLES_LOADED'] = true; ?>
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>
<main>
    <div class="page-head">
        <div>
            <h1>Statistik</h1>
            <p class="muted">Alarme, Benutzer, Schichten, Abwesenheiten und Auslastung auf einen Blick.</p>
        </div>
        <p class="muted">Stand: <?= h((new DateTime())->format('d.m.Y H:i')) ?></p>
    </div>

    <?php if ($success_message !== ''): ?>
        <div class="message"><?= h($success_message) ?></div>
    <?php endif; ?>
    <?php if ($error_message !== ''): ?>
        <div class="error"><?= $error_message ?></div>
    <?php endif; ?>

    <details class="panel compact-import">
        <summary>Statistik als CSV exportieren</summary>
        <p class="muted">Downloads werden mit Semikolon getrennt und enthalten die Rohdaten der jeweiligen Tabelle.</p>
        <div class="export-actions">
            <a class="button" href="?export=alarms">Alarme</a>
            <a class="button" href="?export=users">Benutzer</a>
            <a class="button" href="?export=shifts">Schichten</a>
            <a class="button" href="?export=absences">Abwesenheiten</a>
        </div>
    </details>

    <div class="tabs" role="tablist" aria-label="Statistik Bereiche">
        <button class="tab-button active" type="button" data-tab="overview">Übersicht</button>
        <button class="tab-button" type="button" data-tab="alarms">Alarme</button>
        <button class="tab-button" type="button" data-tab="users">Benutzer</button>
        <button class="tab-button" type="button" data-tab="shifts">Schichten</button>
        <button class="tab-button" type="button" data-tab="absences">Abwesenheiten</button>
    </div>

    <div class="tab-panel active" id="tab-overview">
    <section class="grid kpis">
        <div class="kpi"><span>Alarme</span><strong><?= h($totalAlarms) ?></strong></div>
        <div class="kpi"><span>Schichten</span><strong><?= h($totalShifts) ?></strong></div>
        <div class="kpi"><span>Benutzer</span><strong><?= h($totalUsers) ?></strong></div>
        <div class="kpi"><span>Ø Alarme / Schuljahr</span><strong><?= h($avgAlarmsPerSchoolYear) ?></strong></div>
        <div class="kpi"><span>Ø Schichtdauer</span><strong><?= h($avgShiftHours) ?>h</strong></div>
        <div class="kpi"><span>Ungelesene Meldungen</span><strong><?= h($unreadNotifications) ?></strong></div>
    </section>

    <section class="section grid three">
        <div class="panel">
            <h2>Alarme nach Ort</h2>
            <?= bar_list($alarmByLocation) ?>
        </div>
        <div class="panel">
            <h2>Alarme nach Grund</h2>
            <?= bar_list($alarmByReason) ?>
        </div>
        <div class="panel">
            <h2>Alarme nach Stunde</h2>
            <?= bar_list($alarmByHour, 12) ?>
        </div>
    </section>

    <section class="section grid three">
        <div class="panel">
            <h2>Meist in Schichten</h2>
            <?= bar_list($mostUsed) ?>
        </div>
        <div class="panel">
            <h2>Wenig in Schichten</h2>
            <?= bar_list($leastUsed, 8, 'asc') ?>
        </div>
        <div class="panel">
            <h2>Meist abwesend</h2>
            <?= bar_list($mostAbsent) ?>
        </div>
    </section>

    <section class="section grid three">
        <div class="panel">
            <h2>Rollen der Benutzer</h2>
            <?= bar_list($roleCounts) ?>
        </div>
        <div class="panel">
            <h2>Qualifikationen</h2>
            <?= bar_list($tagCounts) ?>
        </div>
        <div class="panel">
            <h2>Alarme pro Schuljahr</h2>
            <?= bar_list($alarmBySchoolYear, 8) ?>
        </div>
    </section>

    </div>

    <div class="tab-panel" id="tab-alarms">
    <section class="section panel" id="alarms">
        <h2>Alle Alarme</h2>
        <div class="toolbar" data-controls="alarm-table">
            <input type="search" data-filter="search" placeholder="Alarm suchen: Ort, Grund, Person, ID">
            <input type="date" data-filter="date-from">
            <input type="date" data-filter="date-to">
            <select data-filter="severity">
                <option value="">Alle Stufen</option>
                <?php foreach (array_keys($alarmBySeverity) as $severity): ?>
                    <option value="<?= h($severity) ?>">Stufe <?= h($severity) ?></option>
                <?php endforeach; ?>
            </select>
            <span></span>
        </div>
        <div class="table-wrap">
            <table id="alarm-table" class="data-table">
                <thead>
                <tr>
                    <th>ID</th><th>Zeit</th><th>Ort</th><th>Stufe</th><th>Grund</th><th>Schicht</th><th>Zugewiesen</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($alarms as $alarm): ?>
                    <tr data-date="<?= h(!empty($alarm['time']) ? dt($alarm['time'], 'Y-m-d') : '') ?>" data-severity="<?= h($alarm['severity'] ?? '-') ?>">
                        <td><?= h($alarm['id']) ?></td>
                        <td><?= h(dt($alarm['time'])) ?></td>
                        <td><?= h($alarm['location'] ?: '-') ?></td>
                        <td><?= h($alarm['severity'] ?? '-') ?></td>
                        <td><?= h($alarm['reason'] ?: '-') ?></td>
                        <td>#<?= h($alarm['shift_id'] ?: '-') ?> <span class="muted"><?= h($alarm['shift_start'] ? dt($alarm['shift_start'], 'd.m. H:i') : '') ?></span></td>
                        <td><?= h($alarm['shift_people']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    </div>

    <div class="tab-panel" id="tab-users">
    <section class="section panel" id="users">
        <h2>Alle Benutzer</h2>
        <div class="toolbar" data-controls="user-table">
            <input type="search" data-filter="search" placeholder="Benutzer suchen: Name, Klasse, Tag">
            <select data-filter="role">
                <option value="">Alle Rollen</option>
                <?php foreach (array_keys($roleCounts) as $roleLabel): ?>
                    <option value="<?= h($roleLabel) ?>"><?= h($roleLabel) ?></option>
                <?php endforeach; ?>
            </select>
            <select data-filter="tag">
                <option value="">Alle Qualifikationen</option>
                <?php foreach ($tagMap as $tag): ?>
                    <option value="<?= h($tag['name']) ?>"><?= h($tag['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select data-filter="gender">
                <option value="">Alle Geschlechter</option>
                <option value="Weiblich">Weiblich</option>
                <option value="Männlich">Männlich</option>
                <option value="Unbekannt">Unbekannt</option>
            </select>
            <select data-filter="usage">
                <option value="">Alle Einsätze</option>
                <option value="unused">Noch nie eingeteilt</option>
                <option value="used">Schon eingeteilt</option>
            </select>
        </div>
        <div class="table-wrap">
            <table id="user-table" class="data-table">
                <thead>
                <tr>
                    <th>ID</th><th>Name</th><th>Username</th><th>Rolle</th><th>Klasse</th><th>Qualifikationen</th><th>Schichtnutzung</th><th>Primär</th><th>Backup</th><th>Abwesenheiten</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $user):
                    $uid = (int)$user['id'];
                    $gender = (string)($user['gender'] ?? '') === '1' ? 'Männlich' : ((string)($user['gender'] ?? '') === '0' ? 'Weiblich' : 'Unbekannt');
                    ?>
                    <tr data-role="<?= h($user['role_name']) ?>" data-tag="<?= h(implode(' ', $user['tag_names'])) ?>" data-gender="<?= h($gender) ?>" data-usage="<?= ($shiftUse[$uid] ?? 0) > 0 ? 'used' : 'unused' ?>">
                        <td><?= h($uid) ?></td>
                        <td><?= h($user['name'] ?: '-') ?></td>
                        <td><?= h($user['username']) ?></td>
                        <td><?= h($user['role_name']) ?></td>
                        <td><?= h($user['class'] ?: '-') ?></td>
                        <td>
                            <?php foreach ($user['tag_names'] as $tagName): ?>
                                <?php $color = $tagColorsByName[$tagName] ?? '#98a2b3'; ?>
                                <span class="pill"><span class="tag-dot" style="background:<?= h($color) ?>"></span><?= h($tagName) ?></span>
                            <?php endforeach; ?>
                            <?= $user['tag_names'] ? '' : '-' ?>
                        </td>
                        <td><?= h($shiftUse[$uid] ?? 0) ?></td>
                        <td><?= h($primaryShiftUse[$uid] ?? 0) ?></td>
                        <td><?= h($backupShiftUse[$uid] ?? 0) ?></td>
                        <td><?= h($absenceCounts[$uid] ?? 0) ?> (<?= h(round($absenceHours[$uid] ?? 0, 1)) ?>h)</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    </div>

    <div class="tab-panel" id="tab-shifts">
    <section class="section panel" id="shifts">
        <h2>Alle Schichten</h2>
        <div class="toolbar" data-controls="shift-table">
            <input type="search" data-filter="search" placeholder="Schicht suchen: Person, ID, Datum">
            <input type="date" data-filter="date-from">
            <input type="date" data-filter="date-to">
            <select data-filter="coverage">
                <option value="">Alle Besetzungen</option>
                <option value="empty">Ohne primäre Personen</option>
                <option value="partial">1-2 primäre Personen</option>
                <option value="full">3+ primäre Personen</option>
            </select>
            <select data-filter="backup">
                <option value="">Alle Backups</option>
                <option value="yes">Mit Backup</option>
                <option value="no">Ohne Backup</option>
            </select>
        </div>
        <div class="table-wrap">
            <table id="shift-table" class="data-table">
                <thead>
                <tr>
                    <th>ID</th><th>Start</th><th>Ende</th><th>Dauer</th><th>Primär</th><th>Backup</th><th>Besetzung</th><th>Alarme</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($shifts as $shift):
                    $shiftAlarmCount = count(array_filter($alarms, fn($alarm) => (int)($alarm['shift_id'] ?? 0) === (int)$shift['id']));
                    $coverageType = $shift['coverage'] <= 0 ? 'empty' : ($shift['coverage'] <= 2 ? 'partial' : 'full');
                    ?>
                    <tr data-date="<?= h(!empty($shift['start_time']) ? dt($shift['start_time'], 'Y-m-d') : '') ?>" data-coverage="<?= h($coverageType) ?>" data-backup="<?= $shift['backup_coverage'] > 0 ? 'yes' : 'no' ?>">
                        <td><?= h($shift['id']) ?></td>
                        <td><?= h(dt($shift['start_time'])) ?></td>
                        <td><?= h(dt($shift['end_time'])) ?></td>
                        <td><?= h($shift['hours'] ?? '-') ?>h</td>
                        <td><?= h($shift['primary_names']) ?></td>
                        <td><?= h($shift['backup_names']) ?></td>
                        <td><?= h($shift['coverage']) ?> primär / <?= h($shift['backup_coverage']) ?> backup</td>
                        <td><?= h($shiftAlarmCount) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    </div>

    <div class="tab-panel" id="tab-absences">
    <section class="section panel" id="absences">
        <h2>Abwesenheiten</h2>
        <div class="toolbar" data-controls="absence-table">
            <input type="search" data-filter="search" placeholder="Abwesenheit suchen: Name, Grund, Schicht">
            <input type="date" data-filter="date-from">
            <input type="date" data-filter="date-to">
            <select data-filter="reason">
                <option value="">Alle Gründe</option>
                <?php foreach (array_keys($absenceReasonCounts) as $reason): ?>
                    <option value="<?= h($reason) ?>"><?= h($reason) ?></option>
                <?php endforeach; ?>
            </select>
            <span></span>
        </div>
        <div class="table-wrap">
            <table id="absence-table" class="data-table">
                <thead>
                <tr>
                    <th>ID</th><th>Person</th><th>Von</th><th>Bis</th><th>Dauer</th><th>Grund</th><th>Schichten</th><th>Erstellt</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($absences as $absence): ?>
                    <tr data-date="<?= h(!empty($absence['starts_at']) ? dt($absence['starts_at'], 'Y-m-d') : '') ?>" data-reason="<?= h($absence['reason'] ?: '-') ?>">
                        <td><?= h($absence['id']) ?></td>
                        <td><?= h($absence['user_name']) ?></td>
                        <td><?= h(dt($absence['starts_at'])) ?></td>
                        <td><?= h(dt($absence['ends_at'])) ?></td>
                        <td><?= h($absence['hours'] ?? '-') ?>h</td>
                        <td><?= h($absence['reason'] ?: '-') ?></td>
                        <td><?= h($absence['shift_ids'] ? implode(', ', $absence['shift_ids']) : '-') ?></td>
                        <td><?= h(dt($absence['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    </div>
</main>

<script>
    document.querySelectorAll('.tab-button').forEach((button) => {
        button.addEventListener('click', () => {
            document.querySelectorAll('.tab-button').forEach((item) => item.classList.remove('active'));
            document.querySelectorAll('.tab-panel').forEach((panel) => panel.classList.remove('active'));
            button.classList.add('active');
            document.getElementById(`tab-${button.dataset.tab}`).classList.add('active');
        });
    });

    function rowText(row) {
        return row.textContent.toLowerCase();
    }

    function cellSortValue(cell) {
        const value = cell.textContent.trim();
        const dateMatch = value.match(/^(\d{2})\.(\d{2})\.(\d{4})(?:\s+(\d{2}):(\d{2}))?/);

        if (dateMatch) {
            const [, day, month, year, hour = '00', minute = '00'] = dateMatch;
            return { type: 'number', value: new Date(`${year}-${month}-${day}T${hour}:${minute}:00`).getTime() };
        }

        const ipMatch = value.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);

        if (ipMatch) {
            const parts = ipMatch.slice(1).map(Number);
            return { type: 'number', value: parts.reduce((total, part) => total * 256 + part, 0) };
        }

        const numericText = value.replace(',', '.').replace(/[^\d.-]/g, '');
        const numericValue = Number(numericText);

        if (numericText !== '' && !Number.isNaN(numericValue) && value.match(/\d/)) {
            return { type: 'number', value: numericValue };
        }

        return { type: 'text', value: value.toLowerCase() };
    }

    function compareCells(a, b, index, direction) {
        const av = cellSortValue(a.children[index]);
        const bv = cellSortValue(b.children[index]);
        let result;

        if (av.type === 'number' && bv.type === 'number') {
            result = av.value - bv.value;
        } else {
            result = String(av.value).localeCompare(String(bv.value), 'de', { numeric: true, sensitivity: 'base' });
        }

        return direction === 'asc' ? result : -result;
    }

    function updateSortArrows(table) {
        table.querySelectorAll('th').forEach((th) => {
            const label = th.dataset.label || th.textContent.trim();
            th.dataset.label = label;
            th.classList.remove('sorted');

            const direction = th.dataset.sort;
            const arrow = direction === 'asc' ? '▲' : direction === 'desc' ? '▼' : '';

            th.innerHTML = '';
            th.append(document.createTextNode(label));

            if (arrow) {
                const span = document.createElement('span');
                span.className = 'sort-arrow';
                span.textContent = arrow;
                th.appendChild(span);
                th.classList.add('sorted');
            }
        });
    }

    document.querySelectorAll('.data-table').forEach((table) => {
        table.querySelectorAll('th').forEach((th, index) => {
            th.classList.add('sortable');
            th.dataset.label = th.textContent.trim();

            th.addEventListener('click', () => {
                const current = th.dataset.sort === 'asc' ? 'desc' : 'asc';

                table.querySelectorAll('th').forEach((other) => {
                    delete other.dataset.sort;
                });

                th.dataset.sort = current;

                const rows = Array.from(table.tBodies[0].rows);
                rows.sort((a, b) => compareCells(a, b, index, current));
                rows.forEach((row) => table.tBodies[0].appendChild(row));

                updateSortArrows(table);
            });
        });

        updateSortArrows(table);
    });

    document.querySelectorAll('[data-controls]').forEach((toolbar) => {
        const table = document.getElementById(toolbar.dataset.controls);
        const filters = Array.from(toolbar.querySelectorAll('[data-filter]'));

        function applyFilters() {
            const values = Object.fromEntries(filters.map((filter) => [filter.dataset.filter, filter.value.toLowerCase()]));
            Array.from(table.tBodies[0].rows).forEach((row) => {
                let visible = true;
                const text = rowText(row);

                if (values.search && !text.includes(values.search)) visible = false;
                if (values['date-from'] && (row.dataset.date || '') < values['date-from']) visible = false;
                if (values['date-to'] && (row.dataset.date || '') > values['date-to']) visible = false;

                ['severity', 'overlap', 'role', 'gender', 'usage', 'coverage', 'backup', 'reason'].forEach((key) => {
                    if (values[key] && (row.dataset[key] || '').toLowerCase() !== values[key]) {
                        visible = false;
                    }
                });

                if (values.tag && !(row.dataset.tag || '').toLowerCase().includes(values.tag)) {
                    visible = false;
                }

                row.style.display = visible ? '' : 'none';
            });
        }

        filters.forEach((filter) => filter.addEventListener('input', applyFilters));
        filters.forEach((filter) => filter.addEventListener('change', applyFilters));
    });
</script>
</body>
</html>
