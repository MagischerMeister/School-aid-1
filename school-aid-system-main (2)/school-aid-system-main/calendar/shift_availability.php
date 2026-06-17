<?php

if (!function_exists('calendar_table_exists')) {
    function calendar_table_exists(PDO $pdo, string $tableName): bool {
        static $cache = [];

        if (array_key_exists($tableName, $cache)) {
            return $cache[$tableName];
        }

        try {
            $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$tableName]);
            $cache[$tableName] = (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $cache[$tableName] = false;
        }

        return $cache[$tableName];
    }
}

if (!function_exists('calendar_datetime_for_db')) {
    function calendar_datetime_for_db(?string $value): ?string {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        try {
            return (new DateTime($value))->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('calendar_normalise_user_ids')) {
    function calendar_normalise_user_ids($value): array {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }
}

if (!function_exists('calendar_assignment_user_ids')) {
    function calendar_assignment_user_ids(array $assignment, bool $unique = true): array {
        $ids = [];

        foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
            if (!empty($assignment[$field]) && is_numeric($assignment[$field])) {
                $ids[] = (int) $assignment[$field];
            }
        }

        foreach (calendar_normalise_user_ids($assignment['medics'] ?? []) as $id) {
            $ids[] = $id;
        }

        foreach (calendar_normalise_user_ids($assignment['b_medics'] ?? []) as $id) {
            $ids[] = $id;
        }

        return $unique ? array_values(array_unique($ids)) : $ids;
    }
}

if (!function_exists('calendar_duplicate_assignment_ids')) {
    function calendar_duplicate_assignment_ids(array $assignment): array {
        $counts = array_count_values(calendar_assignment_user_ids($assignment, false));

        return array_values(array_map('intval', array_keys(array_filter(
            $counts,
            fn($count) => $count > 1
        ))));
    }
}

if (!function_exists('calendar_absence_overlaps')) {
    function calendar_absence_overlaps(PDO $pdo, string $startTime, string $endTime, array $userIds = []): array {
        if (!calendar_table_exists($pdo, 'absences')) {
            return [];
        }

        $params = [
            'end_time' => $endTime,
            'start_time' => $startTime,
        ];

        $userFilter = '';
        if (!empty($userIds)) {
            $placeholders = [];
            foreach (array_values(array_unique($userIds)) as $index => $userId) {
                $key = 'user_id_' . $index;
                $placeholders[] = ':' . $key;
                $params[$key] = (int) $userId;
            }
            $userFilter = ' AND a.user_id IN (' . implode(', ', $placeholders) . ')';
        }

        $sql = "SELECT a.user_id,
                       COALESCE(u.name, CONCAT('User #', a.user_id)) AS name,
                       MIN(a.starts_at) AS starts_at,
                       MAX(a.ends_at) AS ends_at
                FROM absences a
                LEFT JOIN users u ON u.id = a.user_id
                WHERE a.starts_at < :end_time
                  AND a.ends_at > :start_time
                  {$userFilter}
                GROUP BY a.user_id, u.name
                ORDER BY name";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('calendar_absence_conflict_message')) {
    function calendar_absence_conflict_message(array $conflicts): string {
        $names = array_map(function (array $row): string {
            $name = (string) ($row['name'] ?? ('User #' . ($row['user_id'] ?? '?')));
            $start = (string) ($row['starts_at'] ?? '');
            $end = (string) ($row['ends_at'] ?? '');

            return trim($name . ' (' . $start . ' bis ' . $end . ')');
        }, $conflicts);

        $prefix = count($names) === 1
            ? 'Diese Person ist während des Schichtzeitraums abwesend: '
            : 'Diese Personen sind während des Schichtzeitraums abwesend: ';

        return $prefix . implode(', ', $names) . '.';
    }
}
