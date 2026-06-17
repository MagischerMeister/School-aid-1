<?php

$envPath = realpath(__DIR__ . '/../../.env');

if ($envPath === false || !file_exists($envPath)) {
    die("Missing .env file");
}

$env = parse_ini_file($envPath);

if ($env === false) {
    die("Failed to parse .env");
}

$dsn = "mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASS'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    die($e->getMessage());
}