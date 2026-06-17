<?php
require_once __DIR__ . "/php/core/core.php";

if(!is_logged_in()){
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

if (is_logged_in()) {
    header("Location: " . BASE_URL . "/dashboard/index.php");
    exit();
}


