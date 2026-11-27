<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dawn\PayrollLeave\Database\Connection;

Connection::loadEnv(__DIR__ . '/../.env');

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$db   = getenv('DB_NAME') ?: 'payroll_leave';
$user = getenv('DB_USER') ?: 'erp_user';
$pass = getenv('DB_PASSWORD') ?: 'erp_pass';

$pdo = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port), $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$safeDb = str_replace('`', '', $db);
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}`");
$pdo->exec("USE `{$safeDb}`");

$schemaSql = file_get_contents(__DIR__ . '/../schema.sql');
if ($schemaSql === false) {
    fwrite(STDERR, "Could not read schema.sql\n");
    exit(1);
}
$pdo->exec($schemaSql);
echo "Applied schema.sql\n";

$migrationFiles = glob(__DIR__ . '/../migrations/*.sql') ?: [];
sort($migrationFiles);
foreach ($migrationFiles as $migration) {
    $sql = file_get_contents($migration);
    if ($sql !== false) {
        $pdo->exec($sql);
        echo 'Applied migration: ' . basename($migration) . "\n";
    }
}

$seedPath = $argv[1] ?? null;
if ($seedPath !== null) {
    $seedSql = file_get_contents($seedPath);
    if ($seedSql === false) {
        fwrite(STDERR, "Could not read seed file: {$seedPath}\n");
        exit(1);
    }
    $pdo->exec($seedSql);
    echo "Applied seed SQL from {$seedPath}\n";
}
