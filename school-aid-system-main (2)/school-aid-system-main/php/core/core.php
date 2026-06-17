<?php
require_once __DIR__ . "/db_connection.php";

//ini_set('display_errors', 1);
//ini_set('display_startup_errors', 1);
//error_reporting(E_ALL);

if (!defined('BASE_URL')) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'school-aid-system.jmf-gym.org';
    define('BASE_URL', $scheme . '://' . $host . '/school-aid-system');
}

if (!isset($_SESSION)) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
}

if (!function_exists('db_query')) {
    function db_query(PDO $pdo, string $sql, array $params = []): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        if (preg_match('/^\s*(SELECT|SHOW|DESCRIBE|PRAGMA)/i', $sql)) {
            return $stmt->fetchAll();
        }

        return [
            'rowCount'     => $stmt->rowCount(),
            'lastInsertId' => $pdo->lastInsertId()
        ];
    }
}

if (!function_exists('is_logged_in')) {
    function is_logged_in(): bool {
        if (!isset($_SESSION['user_id']) || (int) $_SESSION['user_id'] <= 0) {
            return false;
        }

        global $pdo;
        if (!$pdo instanceof PDO) {
            return true;
        }

        try {
            $stmt = $pdo->prepare("SELECT id, role, username FROM users WHERE id = :id LIMIT 1");
            $stmt->execute(['id' => (int) $_SESSION['user_id']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_destroy();
                }
                return false;
            }

            $_SESSION['role']     = $user['role'];
            $_SESSION['username'] = $user['username'];
            return true;
        } catch (Throwable $e) {
            return true;
        }
    }
}

if (!function_exists('hash_password')) {
    function hash_password(string $password): string {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }
}

if (!function_exists('verify_password')) {
    function verify_password(string $password, string $hash): bool {
        return password_verify($password, $hash);
    }
}

if (!function_exists('generate_random_password')) {
    function generate_random_password(int $length = 12): string {
        $alphabet  = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%';
        $max_index = strlen($alphabet) - 1;
        $password  = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, $max_index)];
        }

        return $password;
    }
}

if (!function_exists('ensure_visible_password_column')) {
    function ensure_visible_password_column(PDO $pdo): void {
        static $checked = false;

        if ($checked) {
            return;
        }

        $checked = true;
        $columns = db_query($pdo, "SHOW COLUMNS FROM users LIKE 'password_visible'");

        if (empty($columns)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN password_visible VARCHAR(255) NULL AFTER password");
        }
    }
}