<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/core/db_connection.php';

if (is_logged_in()) {
    header('Location: ' . BASE_URL . '/dashboard/');
    exit();
}

$error = '';

if (!function_exists('authenticate_user')) {
    function authenticate_user(string $username, string $password)
    {
        global $pdo;
        $user = db_query($pdo, 'SELECT * FROM users WHERE username = :username', ['username' => $username])[0] ?? null;

        if ($user && verify_password($password, $user['password'])) {
            return $user;
        }

        return false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    $user = authenticate_user($username, $password);
    if ($user) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];

        if (isset($_POST['remember'])) {
            $token = bin2hex(random_bytes(32));
            setcookie('remember_token', $token, time() + 60 * 60 * 24 * 30, '/', '', true, true);
        }

        if ((int)($user['password_reset'] ?? 0) === 1) {
            $_SESSION['force_password_change'] = true;
            header('Location: ' . BASE_URL . '/account/');
            exit();
        }

        header('Location: ' . BASE_URL . '/dashboard/');
        exit();
    }

    $error = 'Benutzername oder Passwort ist falsch.';
}

$GLOBALS['APP_STYLES_LOADED'] = true;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Login</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
</head>
<body>
<main class="auth-shell">
    <section class="auth-card">
        <img src="<?= BASE_URL ?>/img/schoolaid.svg" alt="School Aid" class="auth-logo">
        <div class="page-head">
            <div>
                <h1>School Aid</h1>
                <p class="muted">Bitte anmelden, um fortzufahren.</p>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form action="<?= BASE_URL ?>/login/" method="post">
            <label for="username">Username</label>
            <input id="username" type="text" maxlength="250" name="username" autocomplete="username" required>

            <label for="password">Passwort</label>
            <input id="password" type="password" maxlength="250" name="password" autocomplete="current-password" required>

            <label style="display:flex;align-items:center;gap:8px;font-weight:600;">
                <input type="checkbox" name="remember" style="width:auto;">
                Eingeloggt bleiben
            </label>

            <button type="submit">Anmelden</button>
        </form>
    </section>
</main>
</body>
</html>
