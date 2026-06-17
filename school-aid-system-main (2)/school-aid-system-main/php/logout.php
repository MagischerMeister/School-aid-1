<?php
require_once __DIR__ . "/core/core.php";

function delete_cookie($name) {
    setcookie($name, '', time() - 3600, '/');
}

session_unset();
session_destroy();
delete_cookie('remember_token');
header("Location: " . BASE_URL . "/login/index.php");
exit();
