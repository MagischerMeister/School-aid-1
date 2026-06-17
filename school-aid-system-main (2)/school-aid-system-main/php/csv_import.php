<?php

declare(strict_types=1);

function csv_import_detect_delimiter(string $line): string
{
    $delimiters = ["," => 0, ";" => 0, "\t" => 0];
    foreach ($delimiters as $delimiter => $count) {
        $delimiters[$delimiter] = substr_count($line, $delimiter);
    }

    arsort($delimiters);
    return (string)array_key_first($delimiters);
}

function csv_import_read_uploaded_file(array $file, array $fallbackHeaders = []): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('CSV-Datei konnte nicht hochgeladen werden.');
    }

    $name = (string)($file['name'] ?? '');
    if (!preg_match('/\.csv$/i', $name)) {
        throw new RuntimeException('Bitte eine CSV-Datei hochladen.');
    }

    $path = (string)($file['tmp_name'] ?? '');
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('CSV-Datei konnte nicht gelesen werden.');
    }

    $firstLine = fgets($handle);
    if ($firstLine === false) {
        fclose($handle);
        throw new RuntimeException('CSV-Datei ist leer.');
    }

    $delimiter = csv_import_detect_delimiter($firstLine);
    rewind($handle);

    $headers = fgetcsv($handle, 0, $delimiter);
    if (!is_array($headers) || empty($headers)) {
        fclose($handle);
        throw new RuntimeException('CSV-Kopfzeile fehlt.');
    }

    $rawHeaders = $headers;
    $headers = array_map(static function ($header): string {
        $header = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header);
        return csv_import_normalise_header($header);
    }, $headers);

    $rows = [];
    if (!empty($fallbackHeaders) && !in_array('username', $headers, true)) {
        $row = [];
        foreach ($fallbackHeaders as $index => $header) {
            $row[$header] = trim((string)($rawHeaders[$index] ?? ''));
        }
        if (count(array_filter($row, static fn($value) => trim((string)$value) !== '')) > 0) {
            $rows[] = $row;
        }
        $headers = $fallbackHeaders;
    }

    while (($values = fgetcsv($handle, 0, $delimiter)) !== false) {
        if (count(array_filter($values, static fn($value) => trim((string)$value) !== '')) === 0) {
            continue;
        }

        $row = [];
        foreach ($headers as $index => $header) {
            if ($header !== '') {
                $row[$header] = trim((string)($values[$index] ?? ''));
            }
        }
        $rows[] = $row;
    }

    fclose($handle);
    return $rows;
}

function csv_import_normalise_header(string $header): string
{
    $header = trim(mb_strtolower($header));
    $map = [
        'benutzername' => 'username',
        'nutzername' => 'username',
        'user' => 'username',
        'name' => 'name',
        'voller_name' => 'name',
        'e_mail' => 'email',
        'mail' => 'email',
        'geschlecht' => 'gender',
        'klasse' => 'class',
        'rolle' => 'role',
        'funktionen' => 'tags',
        'qualifikationen' => 'tags',
        'tag_ids' => 'tags',
        'passwort' => 'password',
        'password_visible' => 'password',
        'reset' => 'password_reset',
        'start' => 'start_time',
        'beginn' => 'start_time',
        'von' => 'start_time',
        'ende' => 'end_time',
        'bis' => 'end_time',
        'datum' => 'date',
        'titel' => 'name',
        'bezeichnung' => 'name',
        'typ' => 'type',
        'type' => 'type',
        'rollen' => 'tags',
        'ort' => 'location',
        'stufe' => 'severity',
        'grund' => 'reason',
        'zeit' => 'time',
        'schicht' => 'shift_id',
        'schicht_id' => 'shift_id',
        'person' => 'username',
        'user_id' => 'user_id',
    ];

    $header = str_replace([' ', '-', '.'], '_', $header);
    return $map[$header] ?? $header;
}

function csv_import_value(array $row, array $keys, $default = '')
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && trim((string)$row[$key]) !== '') {
            return trim((string)$row[$key]);
        }
    }

    return $default;
}

function csv_import_parse_datetime($value): ?string
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }

    $formats = [
        'Y-m-d H:i:s',
        'Y-m-d H:i',
        'Y-m-d\TH:i',
        'd.m.Y H:i:s',
        'd.m.Y H:i',
        'd.m.Y',
        'Y-m-d',
    ];

    foreach ($formats as $format) {
        $date = DateTime::createFromFormat($format, $value);
        if ($date instanceof DateTime) {
            if (in_array($format, ['d.m.Y', 'Y-m-d'], true)) {
                $date->setTime(0, 0, 0);
            }
            return $date->format('Y-m-d H:i:s');
        }
    }

    try {
        return (new DateTime($value))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

function csv_import_parse_date($value): ?string
{
    $dateTime = csv_import_parse_datetime($value);
    return $dateTime !== null ? substr($dateTime, 0, 10) : null;
}

function csv_import_parse_id_list($value): array
{
    $value = trim((string)$value);
    if ($value === '') {
        return [];
    }

    $decoded = json_decode($value, true);
    $parts = is_array($decoded) ? $decoded : preg_split('/[|,;]+/', $value);

    $ids = [];
    foreach ($parts ?: [] as $part) {
        if (is_numeric($part) && (int)$part > 0) {
            $ids[] = (int)$part;
        }
    }

    return array_values(array_unique($ids));
}

function csv_import_role($value): int
{
    $value = trim(mb_strtolower((string)$value));
    if ($value === '') {
        return 1;
    }
    if (is_numeric($value)) {
        return max(0, min(2, (int)$value));
    }

    return match ($value) {
        'admin', 'administrator', 'administratoren' => 2,
        'sekretariat', 'secretariat' => 0,
        'sanitaeter', 'sanitäter', 'sanitater' => 1,
        default => 1,
    };
}

function csv_import_gender($value): ?int
{
    $value = trim(mb_strtolower((string)$value));
    if ($value === '') {
        return null;
    }
    if (in_array($value, ['1', 'm', 'maennlich', 'mannlich', 'männlich', 'male'], true)) {
        return 1;
    }
    if (in_array($value, ['0', 'w', 'weiblich', 'female'], true)) {
        return 0;
    }

    return null;
}

function csv_import_tags(PDO $pdo, $value): array
{
    $value = trim((string)$value);
    if ($value === '') {
        return [];
    }

    $ids = csv_import_parse_id_list($value);
    if (!empty($ids)) {
        return $ids;
    }

    $names = array_values(array_filter(array_map('trim', preg_split('/[|,;]+/', $value) ?: [])));
    if (empty($names)) {
        return [];
    }

    $rows = db_query($pdo, 'SELECT id, name FROM tags', []);
    $byName = [];
    foreach ($rows as $row) {
        $byName[mb_strtolower((string)$row['name'])] = (int)$row['id'];
    }

    $result = [];
    foreach ($names as $name) {
        $key = mb_strtolower($name);
        if (isset($byName[$key])) {
            $result[] = $byName[$key];
        }
    }

    return array_values(array_unique($result));
}

function csv_import_user_id(PDO $pdo, array $row): ?int
{
    $userId = csv_import_value($row, ['user_id', 'id'], '');
    if (is_numeric($userId) && (int)$userId > 0) {
        return (int)$userId;
    }

    $username = csv_import_value($row, ['username'], '');
    if ($username === '') {
        return null;
    }

    $user = db_query($pdo, 'SELECT id FROM users WHERE username = :username LIMIT 1', ['username' => $username])[0] ?? null;
    return $user ? (int)$user['id'] : null;
}

function csv_import_users(PDO $pdo, array $rows): array
{
    $created = 0;
    $updated = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $line => $row) {
        $username = csv_import_value($row, ['username'], '');
        if ($username === '') {
            $skipped++;
            $errors[] = 'Zeile ' . ($line + 2) . ': username fehlt.';
            continue;
        }

        $role = csv_import_role(csv_import_value($row, ['role', 'type'], '1'));
        $password = csv_import_value($row, ['password'], '');
        if ($password === '') {
            $password = generate_random_password();
        }

        $tags = $role === 1 ? csv_import_tags($pdo, csv_import_value($row, ['tags', 'rollen'], '')) : [];
        $gender = $role === 1 ? csv_import_gender(csv_import_value($row, ['gender'], '')) : null;
        $email = $role === 1 ? csv_import_value($row, ['email'], '') : '';
        $class = $role === 1 ? csv_import_value($row, ['class'], '') : '';
        $name = csv_import_value($row, ['name'], '');
        $passwordReset = (int)(csv_import_value($row, ['password_reset'], '1') !== '0');

        $existing = db_query($pdo, 'SELECT id FROM users WHERE username = :username LIMIT 1', ['username' => $username])[0] ?? null;
        if ($existing) {
            db_query(
                $pdo,
                "UPDATE users
                 SET name = :name, email = :email, gender = :gender, role = :role,
                     tags = :tags, password_visible = :password_visible,
                     password = :password, password_reset = :password_reset, `class` = :class
                 WHERE id = :id",
                [
                    'id' => (int)$existing['id'],
                    'name' => $name,
                    'email' => $email,
                    'gender' => $gender,
                    'role' => $role,
                    'tags' => json_encode($tags),
                    'password_visible' => $password,
                    'password' => hash_password($password),
                    'password_reset' => $passwordReset,
                    'class' => $class,
                ]
            );
            $updated++;
        } else {
            db_query(
                $pdo,
                "INSERT INTO users
                    (username, name, email, password, password_visible, gender, role, tags, password_reset, `class`)
                 VALUES
                    (:username, :name, :email, :password, :password_visible, :gender, :role, :tags, :password_reset, :class)",
                [
                    'username' => $username,
                    'name' => $name,
                    'email' => $email,
                    'password' => hash_password($password),
                    'password_visible' => $password,
                    'gender' => $gender,
                    'role' => $role,
                    'tags' => json_encode($tags),
                    'password_reset' => $passwordReset,
                    'class' => $class,
                ]
            );
            $created++;
        }
    }

    return compact('created', 'updated', 'skipped', 'errors');
}

function csv_import_statistics(PDO $pdo, string $target, array $rows): array
{
    return match ($target) {
        'alarm' => csv_import_alarms($pdo, $rows),
        'shifts' => csv_import_shifts($pdo, $rows),
        'absences' => csv_import_absences($pdo, $rows),
        default => throw new RuntimeException('Unbekannter Statistik-Importtyp.'),
    };
}

function csv_import_alarms(PDO $pdo, array $rows): array
{
    $created = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $line => $row) {
        $time = csv_import_parse_datetime(csv_import_value($row, ['time', 'date'], ''));
        $severity = (int)csv_import_value($row, ['severity'], '1');
        if ($time === null) {
            $skipped++;
            $errors[] = 'Zeile ' . ($line + 2) . ': time fehlt oder ist ungueltig.';
            continue;
        }

        db_query(
            $pdo,
            "INSERT INTO alarm (shift_id, location, severity, reason, time, active)
             VALUES (:shift_id, :location, :severity, :reason, :time, 0)",
            [
                'shift_id' => csv_import_value($row, ['shift_id'], '') !== '' ? (int)csv_import_value($row, ['shift_id'], '') : null,
                'location' => csv_import_value($row, ['location'], '') ?: null,
                'severity' => max(1, min(3, $severity)),
                'reason' => csv_import_value($row, ['reason'], '') ?: null,
                'time' => $time,
            ]
        );
        $created++;
    }

    return compact('created', 'skipped', 'errors');
}

function csv_import_shifts(PDO $pdo, array $rows): array
{
    $created = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $line => $row) {
        $start = csv_import_parse_datetime(csv_import_value($row, ['start_time', 'date'], ''));
        $end = csv_import_parse_datetime(csv_import_value($row, ['end_time'], ''));
        if ($start === null || $end === null) {
            $skipped++;
            $errors[] = 'Zeile ' . ($line + 2) . ': start_time/end_time fehlt oder ist ungueltig.';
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
                'start_time' => $start,
                'end_time' => $end,
                'leader_id' => csv_import_value($row, ['leader_id'], '') ?: null,
                'backpack_id' => csv_import_value($row, ['backpack_id'], '') ?: null,
                'protocol_id' => csv_import_value($row, ['protocol_id'], '') ?: null,
                'medics' => json_encode(csv_import_parse_id_list(csv_import_value($row, ['medics'], ''))),
                'b_leader_id' => csv_import_value($row, ['b_leader_id'], '') ?: null,
                'b_backpack_id' => csv_import_value($row, ['b_backpack_id'], '') ?: null,
                'b_protocol_id' => csv_import_value($row, ['b_protocol_id'], '') ?: null,
                'b_medics' => json_encode(csv_import_parse_id_list(csv_import_value($row, ['b_medics'], ''))),
            ]
        );
        $created++;
    }

    return compact('created', 'skipped', 'errors');
}

function csv_import_absences(PDO $pdo, array $rows): array
{
    $created = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $line => $row) {
        $userId = csv_import_user_id($pdo, $row);
        $start = csv_import_parse_datetime(csv_import_value($row, ['start_time', 'starts_at', 'date'], ''));
        $end = csv_import_parse_datetime(csv_import_value($row, ['end_time', 'ends_at'], ''));
        if ($userId === null || $start === null || $end === null) {
            $skipped++;
            $errors[] = 'Zeile ' . ($line + 2) . ': user/start/end fehlt oder ist ungueltig.';
            continue;
        }

        db_query(
            $pdo,
            "INSERT INTO absences (user_id, shifts, starts_at, ends_at, reason, created_at)
             VALUES (:user_id, :shifts, :starts_at, :ends_at, :reason, NOW())",
            [
                'user_id' => $userId,
                'shifts' => json_encode(csv_import_parse_id_list(csv_import_value($row, ['shifts', 'shift_id'], ''))),
                'starts_at' => $start,
                'ends_at' => $end,
                'reason' => csv_import_value($row, ['reason'], '') ?: null,
            ]
        );
        $created++;
    }

    return compact('created', 'skipped', 'errors');
}

function csv_import_ensure_calendar_special_days(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS calendar_special_days (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            type VARCHAR(50) NOT NULL DEFAULT 'ferien',
            starts_on DATE NOT NULL,
            ends_on DATE NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function csv_import_calendar_days(PDO $pdo, array $rows): array
{
    csv_import_ensure_calendar_special_days($pdo);

    $created = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $line => $row) {
        $name = csv_import_value($row, ['name'], '');
        $start = csv_import_parse_date(csv_import_value($row, ['start_time', 'date'], ''));
        $end = csv_import_parse_date(csv_import_value($row, ['end_time'], csv_import_value($row, ['start_time', 'date'], '')));
        $type = mb_strtolower(csv_import_value($row, ['type'], 'ferien'));
        if (!in_array($type, ['ferien', 'feiertag'], true)) {
            $type = 'ferien';
        }

        if ($name === '' || $start === null || $end === null) {
            $skipped++;
            $errors[] = 'Zeile ' . ($line + 2) . ': name/start/end fehlt oder ist ungueltig.';
            continue;
        }

        db_query(
            $pdo,
            "INSERT INTO calendar_special_days (name, type, starts_on, ends_on)
             VALUES (:name, :type, :starts_on, :ends_on)",
            [
                'name' => $name,
                'type' => $type,
                'starts_on' => $start,
                'ends_on' => $end,
            ]
        );
        $created++;
    }

    return compact('created', 'skipped', 'errors');
}

function csv_import_read_uploaded_ics(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('ICS-Datei konnte nicht hochgeladen werden.');
    }

    $name = (string)($file['name'] ?? '');
    if (!preg_match('/\.(ics|ical)$/i', $name)) {
        throw new RuntimeException('Bitte eine ICS-Datei hochladen.');
    }

    $content = file_get_contents((string)($file['tmp_name'] ?? ''));
    if ($content === false || trim($content) === '') {
        throw new RuntimeException('ICS-Datei konnte nicht gelesen werden.');
    }

    return $content;
}

function csv_import_unfold_ics(string $content): array
{
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $lines = explode("\n", $content);
    $unfolded = [];

    foreach ($lines as $line) {
        if ($line !== '' && preg_match('/^[ \t]/', $line) && !empty($unfolded)) {
            $unfolded[count($unfolded) - 1] .= ltrim($line);
        } else {
            $unfolded[] = trim($line);
        }
    }

    return $unfolded;
}

function csv_import_ics_property_value(array $event, string $property): ?string
{
    foreach ($event as $line) {
        if (preg_match('/^' . preg_quote($property, '/') . '(?:;[^:]*)?:(.*)$/i', $line, $matches)) {
            return trim($matches[1]);
        }
    }

    return null;
}

function csv_import_ics_date(?string $value): ?string
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }

    if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $value, $matches)) {
        return $matches[1] . '-' . $matches[2] . '-' . $matches[3];
    }

    return csv_import_parse_date($value);
}

function csv_import_ics_days(PDO $pdo, string $content, string $type): array
{
    csv_import_ensure_calendar_special_days($pdo);

    $type = in_array($type, ['ferien', 'feiertag'], true) ? $type : 'ferien';
    $created = 0;
    $skipped = 0;
    $errors = [];
    $event = [];
    $insideEvent = false;

    foreach (csv_import_unfold_ics($content) as $line) {
        if (strcasecmp($line, 'BEGIN:VEVENT') === 0) {
            $insideEvent = true;
            $event = [];
            continue;
        }

        if (strcasecmp($line, 'END:VEVENT') === 0) {
            $name = csv_import_ics_property_value($event, 'SUMMARY') ?? 'Kalendereintrag';
            $start = csv_import_ics_date(csv_import_ics_property_value($event, 'DTSTART'));
            $end = csv_import_ics_date(csv_import_ics_property_value($event, 'DTEND')) ?? $start;

            if ($start === null || $end === null) {
                $skipped++;
                $errors[] = 'Ein ICS-Eintrag ohne gueltiges Startdatum wurde uebersprungen.';
            } else {
                $endDate = new DateTime($end);
                if ($end > $start) {
                    $endDate->modify('-1 day');
                }

                db_query(
                    $pdo,
                    "INSERT INTO calendar_special_days (name, type, starts_on, ends_on)
                     VALUES (:name, :type, :starts_on, :ends_on)",
                    [
                        'name' => $name,
                        'type' => $type,
                        'starts_on' => $start,
                        'ends_on' => $endDate->format('Y-m-d'),
                    ]
                );
                $created++;
            }

            $insideEvent = false;
            $event = [];
            continue;
        }

        if ($insideEvent) {
            $event[] = $line;
        }
    }

    return compact('created', 'skipped', 'errors');
}

function csv_import_summary(string $label, array $result): string
{
    $parts = [$label . ':'];
    foreach (['created' => 'erstellt', 'updated' => 'aktualisiert', 'skipped' => 'uebersprungen'] as $key => $text) {
        if (array_key_exists($key, $result)) {
            $parts[] = (int)$result[$key] . ' ' . $text;
        }
    }

    $message = implode(' ', $parts) . '.';
    if (!empty($result['errors'])) {
        $message .= ' Hinweise: ' . implode(' ', array_slice($result['errors'], 0, 5));
    }

    return $message;
}
