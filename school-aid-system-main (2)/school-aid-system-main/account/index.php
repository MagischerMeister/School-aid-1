<?php
declare(strict_types=1);

require_once __DIR__ . '/../php/core/core.php';
require_once __DIR__ . '/../php/core/db_connection.php';

if (!is_logged_in()) {
    header('Location: ' . BASE_URL . '/login/');
    exit();
}

ensure_visible_password_column($pdo);

$user_id = (int)$_SESSION['user_id'];
$error_message = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $user = db_query($pdo, 'SELECT * FROM users WHERE id = :id', ['id' => $user_id])[0] ?? null;

    if (!$user) {
        $error_message = 'Benutzer nicht gefunden.';
    } elseif (!verify_password($current_password, $user['password'])) {
        $error_message = 'Aktuelles Passwort ist falsch.';
    } elseif ($new_password !== $confirm_password) {
        $error_message = 'Die neuen Passwoerter stimmen nicht ueberein.';
    } elseif (strlen((string)$new_password) < 8) {
        $error_message = 'Das neue Passwort muss mindestens 8 Zeichen lang sein.';
    } else {
        try {
            db_query(
                $pdo,
                'UPDATE users
                 SET password = :password,
                     password_visible = :password_visible,
                     password_reset = :password_reset
                 WHERE id = :id',
                [
                    'password' => hash_password((string)$new_password),
                    'password_visible' => $new_password,
                    'password_reset' => 0,
                    'id' => $user_id,
                ]
            );

            $_SESSION['force_password_change'] = false;
            $success_message = 'Passwort erfolgreich geändert.';
            header('Refresh: 2; url=' . BASE_URL . '/dashboard/index.php');
        } catch (Exception $e) {
            $error_message = 'Fehler: ' . $e->getMessage();
        }
    }
}

$GLOBALS['APP_STYLES_LOADED'] = true;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Passwort ändern</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
</head>
<body>
<?php require_once __DIR__ . '/../php/header.php'; ?>

<main class="app-page narrow">
    <div class="page-head">
        <div>
            <h1>Passwort ändern</h1>
            <p class="muted">Aktuelles Passwort bestätigen und ein neues setzen.</p>
        </div>
    </div>

    <section class="panel">
        <?php if ($error_message !== ''): ?>
            <div class="error"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($success_message !== ''): ?>
            <div class="message"><?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?></div>
            <p class="muted">Sie werden in Kuerze weitergeleitet...</p>
        <?php else: ?>
            <?php if (!empty($_SESSION['force_password_change'])): ?>
                <div class="note">Bitte das generierte Passwort eingeben und danach ein neues Passwort setzen.</div>
            <?php endif; ?>

            <form class="form-stack" method="POST" action="<?= BASE_URL ?>/account/">
                <label for="current_password">Aktuelles Passwort</label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>

                <label for="new_password">Neues Passwort</label>
                <input type="password" id="new_password" name="new_password" autocomplete="new-password" required>

                <label for="confirm_password">Neues Passwort bestätigen</label>
                <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>

                <button type="submit">Passwort ändern</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
