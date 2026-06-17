<?php
include "core/core.php";
include "core/db_connection.php";
include "header.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

ensure_visible_password_column($pdo);

$user_id = $_SESSION['user_id'];
$error_message = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    $user_result = db_query($pdo, "SELECT * FROM users WHERE id = :id", ['id' => $user_id]);
    $user = $user_result[0] ?? null;

    if (!$user) {
        $error_message = "Benutzer nicht gefunden.";
    } elseif (!verify_password($current_password, $user['password'])) {
        $error_message = "Aktuelles Passwort ist falsch.";
    } elseif ($new_password !== $confirm_password) {
        $error_message = "Die neuen Passwoerter stimmen nicht ueberein.";
    } elseif (strlen($new_password) < 8) {
        $error_message = "Das neue Passwort muss mindestens 8 Zeichen lang sein.";
    } else {
        try {
            db_query(
                $pdo,
                "UPDATE users
                 SET password = :password,
                     password_visible = :password_visible,
                     password_reset = :password_reset
                 WHERE id = :id",
                [
                    'password' => hash_password($new_password),
                    'password_visible' => $new_password,
                    'password_reset' => 0,
                    'id' => $user_id
                ]
            );

            $_SESSION['force_password_change'] = false;
            $success_message = "Passwort erfolgreich geaendert.";
            header("Refresh: 2; url=" . BASE_URL . "/dashboard/index.php");
        } catch (Exception $e) {
            $error_message = "Fehler: " . $e->getMessage();
        }
    }
}
?>

<h2>Passwort aendern</h2>

<?php if ($error_message !== ''): ?>
    <div><?= htmlspecialchars($error_message) ?></div>
<?php endif; ?>

<?php if ($success_message !== ''): ?>
    <div><?= htmlspecialchars($success_message) ?></div>
    <p>Sie werden in Kuerze weitergeleitet...</p>
<?php else: ?>
    <?php if (!empty($_SESSION['force_password_change'])): ?>
        <div style="margin-bottom: 12px;">
            Bitte das generierte Passwort eingeben und danach ein neues Passwort setzen.
        </div>
    <?php endif; ?>

    <form method="POST">
        <div>
            <label for="current_password">Aktuelles Passwort:</label>
            <input type="password" id="current_password" name="current_password" required>
        </div>

        <div>
            <label for="new_password">Neues Passwort:</label>
            <input type="password" id="new_password" name="new_password" required>
        </div>

        <div>
            <label for="confirm_password">Neues Passwort bestaetigen:</label>
            <input type="password" id="confirm_password" name="confirm_password" required>
        </div>

        <div>
            <button type="submit">Passwort aendern</button>
        </div>
    </form>
<?php endif; ?>
