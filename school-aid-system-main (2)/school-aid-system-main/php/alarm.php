<?php
declare(strict_types=1);

require_once __DIR__ . '/core/core.php';

if (!function_exists('app_env_value')) {
    function app_env_value(string $key, ?string $default = null): ?string
    {
        static $env = null;

        if ($env === null) {
            $envPath = realpath(__DIR__ . '/../.env');
            $env = ($envPath && file_exists($envPath)) ? (parse_ini_file($envPath) ?: []) : [];
        }

        return isset($env[$key]) && (string)$env[$key] !== '' ? (string)$env[$key] : $default;
    }
}

if (!function_exists('ensure_mobile_alarm_tables')) {
    function ensure_mobile_alarm_tables(PDO $pdo): void
    {
        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS mobile_sessions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token_hash VARCHAR(255) NOT NULL UNIQUE,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS mobile_device_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                device_token VARCHAR(512) NOT NULL UNIQUE,
                device_name VARCHAR(255) NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS alarm_delivery_state (
                id INT AUTO_INCREMENT PRIMARY KEY,
                alarm_id INT NOT NULL,
                user_id INT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'notified',
                role_key VARCHAR(32) NULL,
                role_stage VARCHAR(20) NULL,
                role_index INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_alarm_user (alarm_id, user_id),
                INDEX idx_alarm_status (alarm_id, status),
                INDEX idx_alarm_role (alarm_id, role_key, role_stage, role_index)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}

if (!function_exists('alarm_table_exists')) {
    function alarm_table_exists(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'alarm'");
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('alarm_column_exists')) {
    function alarm_column_exists(PDO $pdo, string $column): bool
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            return false;
        }

        try {
            $stmt = $pdo->prepare("SHOW COLUMNS FROM alarm LIKE ?");
            $stmt->execute([$column]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('ensure_alarm_active_column')) {
    function ensure_alarm_active_column(PDO $pdo): bool
    {
        static $checked = null;

        if ($checked !== null) {
            return $checked;
        }

        if (!alarm_table_exists($pdo)) {
            $checked = false;
            return false;
        }

        if (alarm_column_exists($pdo, 'active')) {
            $checked = true;
            return true;
        }

        try {
            $pdo->exec("ALTER TABLE alarm ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 0");
            $checked = true;
        } catch (Throwable $e) {
            $checked = false;
        }

        return $checked;
    }
}

if (!function_exists('normalise_alarm_row')) {
    function normalise_alarm_row(?array $alarm): ?array
    {
        if (!$alarm) {
            return null;
        }

        return [
            'active' => (int)($alarm['active'] ?? 1) === 1,
            'id' => (int)($alarm['id'] ?? 0),
            'shift_id' => isset($alarm['shift_id']) ? (int)$alarm['shift_id'] : null,
            'room' => (string)($alarm['location'] ?? ''),
            'severity' => max(1, min(5, (int)($alarm['severity'] ?? 1))),
            'description' => (string)($alarm['reason'] ?? ''),
            'reported_at' => (string)($alarm['time'] ?? ''),
        ];
    }
}

if (!function_exists('get_active_alarm')) {
    function get_active_alarm(PDO $pdo): ?array
    {
        if (!ensure_alarm_active_column($pdo)) {
            return null;
        }

        $rows = db_query(
            $pdo,
            'SELECT id, shift_id, location, severity, reason, time, active
             FROM alarm
             WHERE active = 1
             ORDER BY time DESC, id DESC
             LIMIT 1'
        );

        return normalise_alarm_row($rows[0] ?? null);
    }
}

if (!function_exists('get_active_alarm_by_id')) {
    function get_active_alarm_by_id(PDO $pdo, int $alarmId): ?array
    {
        if ($alarmId <= 0 || !ensure_alarm_active_column($pdo)) {
            return null;
        }

        $rows = db_query(
            $pdo,
            'SELECT id, shift_id, location, severity, reason, time, active
             FROM alarm
             WHERE id = ? AND active = 1
             LIMIT 1',
            [$alarmId]
        );

        return normalise_alarm_row($rows[0] ?? null);
    }
}

if (!function_exists('get_alarm_by_id')) {
    function get_alarm_by_id(PDO $pdo, int $alarmId): ?array
    {
        $columns = ensure_alarm_active_column($pdo)
            ? 'id, shift_id, location, severity, reason, time, active'
            : 'id, shift_id, location, severity, reason, time';

        $rows = db_query(
            $pdo,
            "SELECT {$columns} FROM alarm WHERE id = ? LIMIT 1",
            [$alarmId]
        );

        return normalise_alarm_row($rows[0] ?? null);
    }
}

if (!function_exists('create_alarm')) {
    function create_alarm(PDO $pdo, ?int $shiftId, string $location, int $severity, string $reason): int
    {
        if ($shiftId === null || $shiftId <= 0) {
            throw new RuntimeException('Aktuell keine Schulsanitäter verfügbar, bitte wenden Sie sich an das Sekretariat oder direkt an den Notruf (✆112)');
        }

        $severity = max(1, min(5, $severity));

        if (ensure_alarm_active_column($pdo)) {
            db_query($pdo, 'UPDATE alarm SET active = 0 WHERE active = 1');
            db_query(
                $pdo,
                'INSERT INTO alarm (shift_id, location, severity, reason, time, active) VALUES (?, ?, ?, ?, NOW(), 1)',
                [$shiftId, $location, $severity, $reason]
            );
        } else {
            db_query(
                $pdo,
                'INSERT INTO alarm (shift_id, location, severity, reason, time) VALUES (?, ?, ?, ?, NOW())',
                [$shiftId, $location, $severity, $reason]
            );
        }

        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('create_mobile_session')) {
    function create_mobile_session(PDO $pdo, int $userId): string
    {
        ensure_mobile_alarm_tables($pdo);
        $token = bin2hex(random_bytes(32));

        db_query(
            $pdo,
            'INSERT INTO mobile_sessions (user_id, token_hash, created_at, last_used_at) VALUES (?, ?, NOW(), NOW())',
            [$userId, hash('sha256', $token)]
        );

        return $token;
    }
}

if (!function_exists('mobile_user_from_bearer')) {
    function mobile_user_from_bearer(PDO $pdo): ?array
    {
        ensure_mobile_alarm_tables($pdo);
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if (!preg_match('/Bearer\s+(.+)/i', $header, $matches)) {
            return null;
        }

        $rows = db_query(
            $pdo,
            'SELECT users.* FROM mobile_sessions INNER JOIN users ON users.id = mobile_sessions.user_id WHERE mobile_sessions.token_hash = ? LIMIT 1',
            [hash('sha256', trim($matches[1]))]
        );

        if (empty($rows)) {
            return null;
        }

        db_query($pdo, 'UPDATE mobile_sessions SET last_used_at = NOW() WHERE token_hash = ?', [hash('sha256', trim($matches[1]))]);

        return $rows[0];
    }
}

if (!function_exists('mobile_user_from_request')) {
    function mobile_user_from_request(PDO $pdo): ?array
    {
        $user = mobile_user_from_bearer($pdo);
        if ($user) {
            return $user;
        }

        if (!is_logged_in()) {
            return null;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $rows = db_query($pdo, 'SELECT * FROM users WHERE id = ? LIMIT 1', [$userId]);
        return $rows[0] ?? null;
    }
}

if (!function_exists('upsert_mobile_device_token')) {
    function upsert_mobile_device_token(PDO $pdo, int $userId, string $deviceToken, string $deviceName = ''): void
    {
        ensure_mobile_alarm_tables($pdo);

        db_query(
            $pdo,
            'INSERT INTO mobile_device_tokens (user_id, device_token, device_name, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), device_name = VALUES(device_name), updated_at = NOW()',
            [$userId, $deviceToken, $deviceName]
        );
    }
}

if (!function_exists('decode_id_list')) {
    function decode_id_list($json): array
    {
        $decoded = json_decode((string)($json ?? '[]'), true);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $decoded), fn($id) => $id > 0));
    }
}

if (!function_exists('shift_user_ids')) {
    function shift_user_ids(array $shift): array
    {
        $ids = [];

        foreach (['leader_id', 'backpack_id', 'protocol_id', 'b_leader_id', 'b_backpack_id', 'b_protocol_id'] as $field) {
            if (!empty($shift[$field])) {
                $ids[] = (int)$shift[$field];
            }
        }

        return array_values(array_unique(array_merge(
            $ids,
            decode_id_list($shift['medics'] ?? '[]'),
            decode_id_list($shift['b_medics'] ?? '[]')
        )));
    }
}

if (!function_exists('current_alarm_shift')) {
    function current_alarm_shift(PDO $pdo): ?array
    {
        $rows = db_query(
            $pdo,
            'SELECT * FROM shifts WHERE NOW() BETWEEN start_time AND end_time ORDER BY start_time DESC, id DESC LIMIT 1'
        );

        return $rows[0] ?? null;
    }
}

if (!function_exists('device_tokens_for_users')) {
    function device_tokens_for_users(PDO $pdo, array $userIds): array
    {
        ensure_mobile_alarm_tables($pdo);
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));

        if (empty($userIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));

        return db_query(
            $pdo,
            "SELECT user_id, device_token FROM mobile_device_tokens WHERE user_id IN ($placeholders)",
            $userIds
        );
    }
}

if (!function_exists('all_mobile_device_tokens')) {
    function all_mobile_device_tokens(PDO $pdo): array
    {
        ensure_mobile_alarm_tables($pdo);
        return db_query($pdo, 'SELECT user_id, device_token FROM mobile_device_tokens');
    }
}

if (!function_exists('base64url_encode_value')) {
    function base64url_encode_value(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

if (!function_exists('firebase_access_token')) {
    function firebase_access_token(): ?string
    {
        static $cachedToken = null;
        static $cachedUntil = 0;

        if ($cachedToken !== null && time() < $cachedUntil) {
            return $cachedToken;
        }

        $serviceAccountPath = app_env_value('FIREBASE_SERVICE_ACCOUNT');

        if (!$serviceAccountPath) {
            return null;
        }

        if (substr($serviceAccountPath, 0, 1) !== DIRECTORY_SEPARATOR && !preg_match('/^[A-Za-z]:\\\\/', $serviceAccountPath)) {
            $serviceAccountPath = __DIR__ . '/../' . $serviceAccountPath;
        }

        if (!file_exists($serviceAccountPath)) {
            return null;
        }

        $serviceAccount = json_decode((string)file_get_contents($serviceAccountPath), true);
        if (!is_array($serviceAccount) || empty($serviceAccount['client_email']) || empty($serviceAccount['private_key'])) {
            return null;
        }

        $now = time();
        $jwtHeader = base64url_encode_value(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
        $jwtClaim = base64url_encode_value(json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]) ?: '');
        $unsignedJwt = $jwtHeader . '.' . $jwtClaim;
        $signature = '';

        if (!openssl_sign($unsignedJwt, $signature, (string)$serviceAccount['private_key'], OPENSSL_ALGO_SHA256)) {
            return null;
        }

        $jwt = $unsignedJwt . '.' . base64url_encode_value($signature);
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]),
        ]);
        $response = curl_exec($ch);
        

        $decoded = json_decode((string)$response, true);
        $token = is_array($decoded) ? ($decoded['access_token'] ?? null) : null;
        $expiresIn = is_array($decoded) ? (int)($decoded['expires_in'] ?? 3600) : 0;

        if ($token) {
            $cachedToken = $token;
            $cachedUntil = time() + max(60, $expiresIn - 120);
        }

        return $token;
    }
}

if (!function_exists('fcm_payload_for_alarm')) {
    function fcm_payload_for_alarm(string $deviceToken, array $alarm, string $type = 'school_aid_alarm'): array
    {
        return [
            'message' => [
                'token' => $deviceToken,
                'data' => [
                    'type' => $type,
                    'alarm_id' => (string)($alarm['id'] ?? ''),
                    'room' => (string)($alarm['room'] ?? ''),
                    'severity' => (string)($alarm['severity'] ?? ''),
                    'description' => (string)($alarm['description'] ?? ''),
                    'reported_at' => (string)($alarm['reported_at'] ?? ''),
                ],
                'android' => [
                    'priority' => 'HIGH',
                    'ttl' => '10s',
                    'direct_boot_ok' => true,
                ],
            ],
        ];
    }
}

if (!function_exists('send_fcm_messages')) {
    function send_fcm_messages(array $deviceTokens, array $alarm, string $type = 'school_aid_alarm'): array
    {
        $deviceTokens = array_values(array_unique(array_filter(array_map('strval', $deviceTokens), fn($token) => trim($token) !== '')));
        $projectId = app_env_value('FIREBASE_PROJECT_ID');
        $accessToken = firebase_access_token();

        if (empty($deviceTokens)) {
            return [];
        }

        if (!$projectId || !$accessToken) {
            return array_fill(0, count($deviceTokens), ['success' => false, 'error' => 'firebase_not_configured']);
        }

        $multi = curl_multi_init();
        $handles = [];
        $results = [];

        foreach ($deviceTokens as $index => $deviceToken) {
            $payload = fcm_payload_for_alarm($deviceToken, $alarm, $type);
            $ch = curl_init("https://fcm.googleapis.com/v1/projects/$projectId/messages:send");
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
            ]);

            $handles[$index] = $ch;
            curl_multi_add_handle($multi, $ch);
        }

        do {
            $status = curl_multi_exec($multi, $active);
            if ($active) {
                curl_multi_select($multi, 1.0);
            }
        } while ($active && $status === CURLM_OK);

        foreach ($handles as $index => $ch) {
            $response = curl_multi_getcontent($ch);
            $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $results[$index] = [
                'success' => $httpStatus >= 200 && $httpStatus < 300,
                'status' => $httpStatus,
                'response' => $response,
            ];
            curl_multi_remove_handle($multi, $ch);
                   }

        curl_multi_close($multi);
        ksort($results);

        return array_values($results);
    }
}

if (!function_exists('send_fcm_message')) {
    function send_fcm_message(string $deviceToken, array $alarm, string $type = 'school_aid_alarm'): array
    {
        return send_fcm_messages([$deviceToken], $alarm, $type)[0] ?? ['success' => false, 'error' => 'send_failed'];
    }
}

if (!function_exists('shift_primary_user_ids')) {
    function shift_primary_user_ids(array $shift): array
    {
        $ids = [];

        foreach (['leader_id', 'backpack_id', 'protocol_id'] as $field) {
            if (!empty($shift[$field])) {
                $ids[] = (int)$shift[$field];
            }
        }

        return array_values(array_unique(array_merge(
            $ids,
            decode_id_list($shift['medics'] ?? '[]')
        )));
    }
}

if (!function_exists('alarm_delivery_rows')) {
    function alarm_delivery_rows(PDO $pdo, int $alarmId, array $statuses = []): array
    {
        ensure_mobile_alarm_tables($pdo);

        if ($alarmId <= 0) {
            return [];
        }

        $params = [$alarmId];
        $sql = 'SELECT alarm_id, user_id, status, role_key, role_stage, role_index FROM alarm_delivery_state WHERE alarm_id = ?';

        if (!empty($statuses)) {
            $statuses = array_values(array_filter(array_map('strval', $statuses), fn($status) => $status !== ''));
            if (!empty($statuses)) {
                $sql .= ' AND status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
                $params = array_merge($params, $statuses);
            }
        }

        return db_query($pdo, $sql, $params);
    }
}

if (!function_exists('alarm_delivery_user_ids')) {
    function alarm_delivery_user_ids(PDO $pdo, int $alarmId, array $statuses = []): array
    {
        $rows = alarm_delivery_rows($pdo, $alarmId, $statuses);
        return array_values(array_unique(array_filter(array_map(
            fn($row) => (int)($row['user_id'] ?? 0),
            $rows
        ), fn($id) => $id > 0)));
    }
}

if (!function_exists('alarm_delivery_row_for_user')) {
    function alarm_delivery_row_for_user(PDO $pdo, int $alarmId, int $userId): ?array
    {
        if ($alarmId <= 0 || $userId <= 0) {
            return null;
        }

        $rows = db_query(
            $pdo,
            'SELECT alarm_id, user_id, status, role_key, role_stage, role_index
             FROM alarm_delivery_state
             WHERE alarm_id = ? AND user_id = ?
             LIMIT 1',
            [$alarmId, $userId]
        );

        return $rows[0] ?? null;
    }
}

if (!function_exists('alarm_role_context_for_user')) {
    function alarm_role_context_for_user(?array $shift, int $userId): ?array
    {
        if (!$shift || $userId <= 0) {
            return null;
        }

        $singleRoles = [
            'leader' => ['active' => 'leader_id', 'backup' => 'b_leader_id'],
            'backpack' => ['active' => 'backpack_id', 'backup' => 'b_backpack_id'],
            'protocol' => ['active' => 'protocol_id', 'backup' => 'b_protocol_id'],
        ];

        foreach ($singleRoles as $roleKey => $fields) {
            if (!empty($shift[$fields['active']]) && (int)$shift[$fields['active']] === $userId) {
                return ['role_key' => $roleKey, 'role_stage' => 'active', 'role_index' => 0];
            }
            if (!empty($shift[$fields['backup']]) && (int)$shift[$fields['backup']] === $userId) {
                return ['role_key' => $roleKey, 'role_stage' => 'backup', 'role_index' => 0];
            }
        }

        $medics = decode_id_list($shift['medics'] ?? '[]');
        $medicIndex = array_search($userId, $medics, true);
        if ($medicIndex !== false) {
            return ['role_key' => 'medic', 'role_stage' => 'active', 'role_index' => (int)$medicIndex];
        }

        $backupMedics = decode_id_list($shift['b_medics'] ?? '[]');
        $backupMedicIndex = array_search($userId, $backupMedics, true);
        if ($backupMedicIndex !== false) {
            return ['role_key' => 'medic', 'role_stage' => 'backup', 'role_index' => (int)$backupMedicIndex];
        }

        return null;
    }
}

if (!function_exists('upsert_alarm_delivery_state')) {
    function upsert_alarm_delivery_state(
        PDO $pdo,
        int $alarmId,
        int $userId,
        string $status,
        ?string $roleKey = null,
        ?string $roleStage = null,
        int $roleIndex = 0
    ): void {
        ensure_mobile_alarm_tables($pdo);

        if ($alarmId <= 0 || $userId <= 0 || $status === '') {
            return;
        }

        $existing = alarm_delivery_row_for_user($pdo, $alarmId, $userId);
        $keepStatus = $existing['status'] ?? null;

        if ($status === 'notified' && in_array($keepStatus, ['acknowledged', 'declined'], true)) {
            $status = $keepStatus;
        }

        db_query(
            $pdo,
            'INSERT INTO alarm_delivery_state (alarm_id, user_id, status, role_key, role_stage, role_index, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE
                 status = VALUES(status),
                 role_key = VALUES(role_key),
                 role_stage = VALUES(role_stage),
                 role_index = VALUES(role_index),
                 updated_at = NOW()',
            [$alarmId, $userId, $status, $roleKey, $roleStage, $roleIndex]
        );
    }
}

if (!function_exists('mark_alarm_users_as_notified')) {
    function mark_alarm_users_as_notified(PDO $pdo, array $alarm, array $userIds, ?array $shift = null): void
    {
        $alarmId = (int)($alarm['id'] ?? 0);
        if ($alarmId <= 0) {
            return;
        }

        foreach ($userIds as $userId) {
            $userId = (int)$userId;
            if ($userId <= 0) {
                continue;
            }
            $role = alarm_role_context_for_user($shift, $userId);
            upsert_alarm_delivery_state(
                $pdo,
                $alarmId,
                $userId,
                'notified',
                $role['role_key'] ?? null,
                $role['role_stage'] ?? null,
                (int)($role['role_index'] ?? 0)
            );
        }
    }
}

if (!function_exists('record_alarm_user_response')) {
    function record_alarm_user_response(PDO $pdo, array $alarm, int $userId, string $status, ?array $shift = null): void
    {
        $alarmId = (int)($alarm['id'] ?? 0);
        if ($alarmId <= 0 || $userId <= 0) {
            return;
        }

        $shift = $shift ?? alarm_shift_for_alarm($pdo, $alarm);
        $role = alarm_role_context_for_user($shift, $userId);

        upsert_alarm_delivery_state(
            $pdo,
            $alarmId,
            $userId,
            $status,
            $role['role_key'] ?? null,
            $role['role_stage'] ?? null,
            (int)($role['role_index'] ?? 0)
        );
    }
}

if (!function_exists('alarm_shift_for_alarm')) {
    function alarm_shift_for_alarm(PDO $pdo, array $alarm): ?array
    {
        $shiftId = (int)($alarm['shift_id'] ?? 0);

        if ($shiftId > 0) {
            $rows = db_query($pdo, 'SELECT * FROM shifts WHERE id = ? LIMIT 1', [$shiftId]);
            return $rows[0] ?? null;
        }

        return null;
    }
}

if (!function_exists('backup_user_ids_for_decline')) {
    function backup_user_ids_for_decline(?array $shift, ?int $declinedUserId): array
    {
        if (!$shift) {
            return [];
        }

        $declinedUserId = $declinedUserId && $declinedUserId > 0 ? $declinedUserId : null;
        $backupIds = [];
        $slotPairs = [
            ['active' => 'leader_id', 'backup' => 'b_leader_id'],
            ['active' => 'backpack_id', 'backup' => 'b_backpack_id'],
            ['active' => 'protocol_id', 'backup' => 'b_protocol_id'],
        ];

        foreach ($slotPairs as $pair) {
            $activeId = !empty($shift[$pair['active']]) ? (int)$shift[$pair['active']] : 0;
            $backupId = !empty($shift[$pair['backup']]) ? (int)$shift[$pair['backup']] : 0;

            if ($backupId <= 0) {
                continue;
            }

            if ($declinedUserId === null || $activeId === $declinedUserId) {
                $backupIds[] = $backupId;
            }
        }

        $medics = decode_id_list($shift['medics'] ?? '[]');
        $backupMedics = decode_id_list($shift['b_medics'] ?? '[]');
        if ($declinedUserId === null || in_array($declinedUserId, $medics, true)) {
            $backupIds = array_merge($backupIds, $backupMedics);
        }

        if (empty($backupIds)) {
            $backupIds = array_merge(
                array_filter([
                    !empty($shift['b_leader_id']) ? (int)$shift['b_leader_id'] : null,
                    !empty($shift['b_backpack_id']) ? (int)$shift['b_backpack_id'] : null,
                    !empty($shift['b_protocol_id']) ? (int)$shift['b_protocol_id'] : null,
                ]),
                $backupMedics
            );
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $backupIds),
            fn($id) => $id > 0 && ($declinedUserId === null || $id !== $declinedUserId)
        )));
    }
}

if (!function_exists('remaining_backup_candidates_for_role')) {
    function remaining_backup_candidates_for_role(array $shift, array $role): array
    {
        $roleKey = (string)($role['role_key'] ?? '');
        $roleStage = (string)($role['role_stage'] ?? '');
        $roleIndex = (int)($role['role_index'] ?? 0);

        if ($roleKey === 'leader') {
            return $roleStage === 'active' && !empty($shift['b_leader_id']) ? [(int)$shift['b_leader_id']] : [];
        }
        if ($roleKey === 'backpack') {
            return $roleStage === 'active' && !empty($shift['b_backpack_id']) ? [(int)$shift['b_backpack_id']] : [];
        }
        if ($roleKey === 'protocol') {
            return $roleStage === 'active' && !empty($shift['b_protocol_id']) ? [(int)$shift['b_protocol_id']] : [];
        }
        if ($roleKey === 'medic') {
            $backupMedics = decode_id_list($shift['b_medics'] ?? '[]');
            return $roleStage === 'backup'
                ? array_slice($backupMedics, $roleIndex + 1)
                : $backupMedics;
        }

        return [];
    }
}

if (!function_exists('next_backup_user_ids_for_user')) {
    function next_backup_user_ids_for_user(PDO $pdo, array $alarm, int $userId): array
    {
        $shift = alarm_shift_for_alarm($pdo, $alarm);
        $role = alarm_role_context_for_user($shift, $userId);
        $alarmId = (int)($alarm['id'] ?? 0);

        if (!$shift || !$role || $alarmId <= 0) {
            return [];
        }

        $blocked = alarm_delivery_user_ids($pdo, $alarmId, ['declined', 'acknowledged']);
        $blocked[] = $userId;
        $blocked = array_values(array_unique(array_filter(array_map('intval', $blocked), fn($id) => $id > 0)));

        $orderedCandidates = remaining_backup_candidates_for_role($shift, $role);
        $eligible = [];

        foreach ($orderedCandidates as $candidateId) {
            $candidateId = (int)$candidateId;
            if ($candidateId > 0 && !in_array($candidateId, $blocked, true)) {
                $eligible[] = $candidateId;
            }
        }

        return $eligible ? [(int)$eligible[0]] : [];
    }
}

if (!function_exists('alarm_update_user_ids')) {
    function alarm_update_user_ids(PDO $pdo, array $alarm): array
    {
        $alarmId = (int)($alarm['id'] ?? 0);
        if ($alarmId <= 0) {
            return [];
        }

        $rows = alarm_delivery_rows($pdo, $alarmId, ['notified', 'acknowledged']);
        $declinedIds = alarm_delivery_user_ids($pdo, $alarmId, ['declined']);
        $userIds = [];

        foreach ($rows as $row) {
            $userId = (int)($row['user_id'] ?? 0);
            if ($userId > 0 && !in_array($userId, $declinedIds, true)) {
                $userIds[] = $userId;
            }
        }

        return array_values(array_unique($userIds));
    }
}

if (!function_exists('summarise_send_results')) {
    function summarise_send_results(array $results): array
    {
        $sent = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($results as $result) {
            if (($result['success'] ?? false) === true) {
                $sent++;
            } elseif (($result['error'] ?? '') === 'firebase_not_configured') {
                $skipped++;
            } else {
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'skipped' => $skipped];
    }
}

if (!function_exists('notify_shift_users_for_alarm')) {
    function notify_shift_users_for_alarm(PDO $pdo, array $alarm): array
    {
        $shift = alarm_shift_for_alarm($pdo, $alarm);
        $userIds = $shift ? shift_primary_user_ids($shift) : [];
        $tokens = device_tokens_for_users($pdo, $userIds);

        $tokenValues = array_map(fn($token) => (string)$token['device_token'], $tokens);
        $results = send_fcm_messages($tokenValues, $alarm);
        $summary = summarise_send_results($results);
        $sentUserIds = [];

        foreach ($tokens as $index => $tokenRow) {
            if (($results[$index]['success'] ?? false) === true) {
                $sentUserIds[] = (int)($tokenRow['user_id'] ?? 0);
            }
        }

        mark_alarm_users_as_notified($pdo, $alarm, $sentUserIds, $shift);

        return [
            'shift_id' => $shift ? (int)$shift['id'] : null,
            'affected_users' => count($userIds),
            'device_tokens' => count($tokens),
            'fallback_all_devices' => false,
            'sent' => $summary['sent'],
            'failed' => $summary['failed'],
            'skipped' => $summary['skipped'],
        ];
    }
}

if (!function_exists('notify_backup_users_for_alarm')) {
    function notify_backup_users_for_alarm(PDO $pdo, array $alarm, ?int $declinedUserId = null): array
    {
        $shift = alarm_shift_for_alarm($pdo, $alarm);
        if ($declinedUserId !== null) {
            record_alarm_user_response($pdo, $alarm, $declinedUserId, 'declined', $shift);
        }

        $userIds = $declinedUserId !== null
            ? next_backup_user_ids_for_user($pdo, $alarm, $declinedUserId)
            : backup_user_ids_for_decline($shift, $declinedUserId);
        $tokens = device_tokens_for_users($pdo, $userIds);
        $fallback = false;

        if (empty($tokens)) {
            $tokens = [];
            $fallback = true;
        }

        $tokenValues = array_map(fn($token) => (string)$token['device_token'], $tokens);
        $results = send_fcm_messages($tokenValues, $alarm);
        $summary = summarise_send_results($results);
        $sentUserIds = [];

        foreach ($tokens as $index => $tokenRow) {
            if (($results[$index]['success'] ?? false) === true) {
                $sentUserIds[] = (int)($tokenRow['user_id'] ?? 0);
            }
        }

        mark_alarm_users_as_notified($pdo, $alarm, $sentUserIds, $shift);

        return [
            'shift_id' => $shift ? (int)$shift['id'] : null,
            'declined_user_id' => $declinedUserId,
            'backup_users' => count($userIds),
            'device_tokens' => count($tokens),
            'fallback_shift_users' => $fallback,
            'sent' => $summary['sent'],
            'failed' => $summary['failed'],
            'skipped' => $summary['skipped'],
        ];
    }
}

if (!function_exists('notify_alarm_update_for_alarm')) {
    function notify_alarm_update_for_alarm(PDO $pdo, array $alarm): array
    {
        $shift = alarm_shift_for_alarm($pdo, $alarm);
        $userIds = alarm_update_user_ids($pdo, $alarm);
        $tokens = device_tokens_for_users($pdo, $userIds);
        $fallback = false;

        $tokenValues = array_map(fn($token) => (string)$token['device_token'], $tokens);
        $results = send_fcm_messages($tokenValues, $alarm, 'school_aid_alarm_update');
        $summary = summarise_send_results($results);

        return [
            'shift_id' => $shift ? (int)$shift['id'] : null,
            'affected_users' => count($userIds),
            'device_tokens' => count($tokens),
            'fallback_all_devices' => $fallback,
            'sent' => $summary['sent'],
            'failed' => $summary['failed'],
            'skipped' => $summary['skipped'],
        ];
    }
}

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
    header('Content-Type: application/json; charset=utf-8');

    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'not_authenticated',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'success' => true,
        'alarm' => get_active_alarm($pdo),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
