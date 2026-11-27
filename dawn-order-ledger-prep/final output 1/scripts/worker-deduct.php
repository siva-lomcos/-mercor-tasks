<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dawn\PayrollLeave\Database\Connection;
use Dawn\PayrollLeave\Service\LeaveService;

$payloadJson = $argv[1] ?? '[]';
$items = json_decode($payloadJson, true, 512, JSON_THROW_ON_ERROR);
$idempotencyKey = $argv[2] ?? null;

$pdo = Connection::makePdo(__DIR__ . '/../.env');
$service = new LeaveService($pdo);

try {
    $res = $service->deductLeaveBatch($items, $idempotencyKey !== '' ? $idempotencyKey : null);
    echo json_encode(['ok' => true, 'data' => $res], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class . ': ' . $e->getMessage()], JSON_THROW_ON_ERROR) . "\n";
    exit(1);
}
