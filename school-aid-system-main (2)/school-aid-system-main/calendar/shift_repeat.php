<?php
declare(strict_types=1);

function calendar_repeat_ensure_tables(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS calendar_shift_repeat_config (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            source_week_start DATE NOT NULL,
            updated_by INT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS calendar_shift_repeat_runs (
            target_week_start DATE NOT NULL PRIMARY KEY,
            source_week_start DATE NOT NULL,
            cloned_count INT UNSIGNED NOT NULL DEFAULT 0,
            cloned_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function calendar_repeat_week_start(string $date): string
{
    return (new DateTimeImmutable($date))->modify('monday this week')->format('Y-m-d');
}

function calendar_repeat_week_label(?string $weekStart): string
{
    if (!$weekStart) {
        return 'Noch keine Woche ausgewählt';
    }

    $start = new DateTimeImmutable($weekStart);
    $end = $start->modify('+6 days');
    return $start->format('d.m.Y') . ' - ' . $end->format('d.m.Y');
}

function calendar_repeat_selected_week(PDO $pdo): ?string
{
    calendar_repeat_ensure_tables($pdo);
    $row = db_query($pdo, 'SELECT source_week_start FROM calendar_shift_repeat_config WHERE id = 1 LIMIT 1')[0] ?? null;
    return $row ? (string)$row['source_week_start'] : null;
}

function calendar_repeat_save_week(PDO $pdo, string $date, int $userId): string
{
    calendar_repeat_ensure_tables($pdo);
    $weekStart = calendar_repeat_week_start($date);

    db_query(
        $pdo,
        "INSERT INTO calendar_shift_repeat_config (id, source_week_start, updated_by, updated_at)
         VALUES (1, :source_week_start, :updated_by, NOW())
         ON DUPLICATE KEY UPDATE
             source_week_start = VALUES(source_week_start),
             updated_by = VALUES(updated_by),
             updated_at = NOW()",
        [
            'source_week_start' => $weekStart,
            'updated_by' => $userId > 0 ? $userId : null,
        ]
    );

    return $weekStart;
}

function calendar_repeat_clear_week(PDO $pdo): void
{
    calendar_repeat_ensure_tables($pdo);
    db_query($pdo, 'DELETE FROM calendar_shift_repeat_config WHERE id = 1');
}

function calendar_repeat_due_targets(DateTimeImmutable $today): array
{
    $today = $today->setTime(0, 0);
    $currentWeekStart = new DateTimeImmutable(calendar_repeat_week_start($today->format('Y-m-d')));
    $targets = [$currentWeekStart->format('Y-m-d')];

    $thursdayThisWeek = $currentWeekStart->modify('+3 days');
    if ($today >= $thursdayThisWeek) {
        $targets[] = $currentWeekStart->modify('+1 week')->format('Y-m-d');
    }

    return array_values(array_unique($targets));
}

function calendar_repeat_run_exists(PDO $pdo, string $targetWeekStart): bool
{
    $row = db_query(
        $pdo,
        'SELECT target_week_start FROM calendar_shift_repeat_runs WHERE target_week_start = :target_week_start LIMIT 1',
        ['target_week_start' => $targetWeekStart]
    )[0] ?? null;

    return $row !== null;
}

function calendar_repeat_shift_datetime(string $sourceWeekStart, string $targetWeekStart, string $value): string
{
    $sourceWeek = new DateTimeImmutable($sourceWeekStart . ' 00:00:00');
    $valueDate = new DateTimeImmutable($value);
    $valueDay = new DateTimeImmutable($valueDate->format('Y-m-d') . ' 00:00:00');
    $dayOffset = (int)$sourceWeek->diff($valueDay)->format('%r%a');
    $target = new DateTimeImmutable($targetWeekStart . ' ' . $valueDate->format('H:i:s'));

    return $target->modify(($dayOffset >= 0 ? '+' : '') . $dayOffset . ' days')->format('Y-m-d H:i:s');
}

function calendar_repeat_json_value($value): string
{
    if (is_array($value)) {
        return json_encode(array_values($value));
    }

    if (!is_string($value) || trim($value) === '') {
        return '[]';
    }

    return $value;
}

function calendar_repeat_shift_exists(PDO $pdo, array $shift, string $startTime, string $endTime): bool
{
    $row = db_query(
        $pdo,
        "SELECT id
         FROM shifts
         WHERE start_time = :start_time
           AND end_time = :end_time
           AND COALESCE(leader_id, 0) = :leader_id
           AND COALESCE(backpack_id, 0) = :backpack_id
           AND COALESCE(protocol_id, 0) = :protocol_id
           AND COALESCE(medics, '[]') = :medics
           AND COALESCE(b_leader_id, 0) = :b_leader_id
           AND COALESCE(b_backpack_id, 0) = :b_backpack_id
           AND COALESCE(b_protocol_id, 0) = :b_protocol_id
           AND COALESCE(b_medics, '[]') = :b_medics
         LIMIT 1",
        [
            'start_time' => $startTime,
            'end_time' => $endTime,
            'leader_id' => (int)($shift['leader_id'] ?? 0),
            'backpack_id' => (int)($shift['backpack_id'] ?? 0),
            'protocol_id' => (int)($shift['protocol_id'] ?? 0),
            'medics' => calendar_repeat_json_value($shift['medics'] ?? '[]'),
            'b_leader_id' => (int)($shift['b_leader_id'] ?? 0),
            'b_backpack_id' => (int)($shift['b_backpack_id'] ?? 0),
            'b_protocol_id' => (int)($shift['b_protocol_id'] ?? 0),
            'b_medics' => calendar_repeat_json_value($shift['b_medics'] ?? '[]'),
        ]
    )[0] ?? null;

    return $row !== null;
}

function calendar_repeat_clone_week(PDO $pdo, string $sourceWeekStart, string $targetWeekStart): int
{
    $sourceStart = $sourceWeekStart . ' 00:00:00';
    $sourceEnd = (new DateTimeImmutable($sourceWeekStart))->modify('+7 days')->format('Y-m-d 00:00:00');

    $sourceShifts = db_query(
        $pdo,
        "SELECT start_time, end_time, leader_id, backpack_id, protocol_id, medics,
                b_leader_id, b_backpack_id, b_protocol_id, b_medics
         FROM shifts
         WHERE start_time >= :source_start
           AND start_time < :source_end
         ORDER BY start_time, id",
        [
            'source_start' => $sourceStart,
            'source_end' => $sourceEnd,
        ]
    );

    if (empty($sourceShifts)) {
        return 0;
    }

    $inserted = 0;
    foreach ($sourceShifts as $shift) {
        $newStart = calendar_repeat_shift_datetime($sourceWeekStart, $targetWeekStart, (string)$shift['start_time']);
        $newEnd = calendar_repeat_shift_datetime($sourceWeekStart, $targetWeekStart, (string)$shift['end_time']);

        if (calendar_repeat_shift_exists($pdo, $shift, $newStart, $newEnd)) {
            continue;
        }

        db_query(
            $pdo,
            "INSERT INTO shifts
                (start_time, end_time, leader_id, backpack_id, protocol_id, medics,
                 b_leader_id, b_backpack_id, b_protocol_id, b_medics)
             VALUES
                (:start_time, :end_time, :leader_id, :backpack_id, :protocol_id, :medics,
                 :b_leader_id, :b_backpack_id, :b_protocol_id, :b_medics)",
            [
                'start_time' => $newStart,
                'end_time' => $newEnd,
                'leader_id' => $shift['leader_id'] ?: null,
                'backpack_id' => $shift['backpack_id'] ?: null,
                'protocol_id' => $shift['protocol_id'] ?: null,
                'medics' => calendar_repeat_json_value($shift['medics'] ?? '[]'),
                'b_leader_id' => $shift['b_leader_id'] ?: null,
                'b_backpack_id' => $shift['b_backpack_id'] ?: null,
                'b_protocol_id' => $shift['b_protocol_id'] ?: null,
                'b_medics' => calendar_repeat_json_value($shift['b_medics'] ?? '[]'),
            ]
        );
        $inserted++;
    }

    db_query(
        $pdo,
        "INSERT INTO calendar_shift_repeat_runs (target_week_start, source_week_start, cloned_count, cloned_at)
         VALUES (:target_week_start, :source_week_start, :cloned_count, NOW())
         ON DUPLICATE KEY UPDATE
             source_week_start = VALUES(source_week_start),
             cloned_count = VALUES(cloned_count),
             cloned_at = NOW()",
        [
            'target_week_start' => $targetWeekStart,
            'source_week_start' => $sourceWeekStart,
            'cloned_count' => $inserted,
        ]
    );

    return $inserted;
}

function calendar_repeat_clone_due_weeks(PDO $pdo, ?DateTimeImmutable $today = null): array
{
    calendar_repeat_ensure_tables($pdo);
    $sourceWeekStart = calendar_repeat_selected_week($pdo);
    if (!$sourceWeekStart) {
        return ['source_week_start' => null, 'cloned_count' => 0, 'targets' => []];
    }

    $today = $today ?: new DateTimeImmutable('today');
    $clonedCount = 0;
    $targets = [];

    foreach (calendar_repeat_due_targets($today) as $targetWeekStart) {
        if ($targetWeekStart <= $sourceWeekStart || calendar_repeat_run_exists($pdo, $targetWeekStart)) {
            continue;
        }

        $count = calendar_repeat_clone_week($pdo, $sourceWeekStart, $targetWeekStart);
        $clonedCount += $count;
        $targets[] = ['week_start' => $targetWeekStart, 'count' => $count];
    }

    return [
        'source_week_start' => $sourceWeekStart,
        'cloned_count' => $clonedCount,
        'targets' => $targets,
    ];
}
