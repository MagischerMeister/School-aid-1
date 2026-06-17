<?php
include "core/core.php";
include "core/db_connection.php";

$showFormular = true;
if (is_logged_in()) {
    header("Location: " . BASE_URL . "/dashboard/index.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = $_POST['username'] ?? '';
    $password = $_POST['password'] ?? '';

    // Validate and authenticate user
    $user = authenticate_user($username, $password);
    if ($user) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        
        if (isset($_POST['remember'])) {
            $token = bin2hex(random_bytes(32));
            setcookie('remember_token', $token, time() + 60*60*24*30, '/', '', true, true);
        }
        
        // Check if password reset is required
        if ($user['password_reset'] == 1) {
            $_SESSION['force_password_change'] = true;
            header("Location: " . BASE_URL . "/php/change_password.php");
            exit();
        }
        
        
        
        
        header("Location: " . BASE_URL . "/dashboard/index.php");
        exit();
    } else {
        $error = "Invalid username or password.";
        echo "<p style='color:red;'>$error</p>";
    }
}

if($showFormular) { 
    ?>
    <form action="?login=1" method="post">
    Dein Username:<br>
    <input type="username" size="40"  maxlength="250" name="username"><br>

    Dein Passwort:<br>
    <input type="password" size="40"  maxlength="250" name="password"><br>

    <label>
    <input type="checkbox" name="remember"> Eingeloggt bleiben
    </label>
    <br>
    <input type="submit" value="Abschicken">
    </form>
    <?php
} 

function authenticate_user($username, $password) {
    global $pdo;
    $sql = "SELECT * FROM users WHERE username = :username";
    $user = db_query($pdo, $sql, ['username' => $username]);

    $user = $user[0] ?? null;

    if ($user && verify_password($password, $user['password'])) {
        return $user;
    }
    //if ($user && $password === $user['password']) { 
    //    return $user;
    //}
    return false;
}


?>
