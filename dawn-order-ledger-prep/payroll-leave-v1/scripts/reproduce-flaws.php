<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Dawn\PayrollLeave\Database\Connection;
use Dawn\PayrollLeave\Service\LeaveService;
use Dawn\PayrollLeave\Service\PayrollService;

// Child worker mode for multi-process concurrency test
if (($argv[1] ?? '') === '--worker-deduct') {
    $empCode = $argv[2] ?? 'EMP-019';
    $leaveType = $argv[3] ?? 'ANNUAL';
    $days = (float) ($argv[4] ?? 1.0);
    $key = $argv[5] ?? null;

    $pdo = Connection::makePdo(__DIR__ . '/../.env');
    $service = new LeaveService($pdo);
    try {
        $res = $service->deductLeaveBatch([
            ['emp_code' => $empCode, 'leave_type' => $leaveType, 'days' => $days],
        ], $key);
        echo json_encode(['ok' => true, 'data' => $res]) . "\n";
        exit(0);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n";
        exit(1);
    }
}

$pdo = Connection::makePdo(__DIR__ . '/../.env');

echo "=== Reproducing v1 Leave Deduction Race Condition (EMP-019, initial ANNUAL balance) ===\n";
$before = (float) $pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id = lb.employee_id JOIN leave_types lt ON lt.id = lb.leave_type_id WHERE e.emp_code='EMP-019' AND lt.code='ANNUAL'")->fetchColumn();
echo sprintf("Initial EMP-019 ANNUAL balance_days = %.2f\n", $before);

$procs = [];
for ($i = 0; $i < 6; $i++) {
    $cmd = [PHP_BINARY, __FILE__, '--worker-deduct', 'EMP-019', 'ANNUAL', '1.0'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $procs[] = ['proc' => $proc, 'pipes' => $pipes];
}

$succeeded = 0;
foreach ($procs as $p) {
    $out = stream_get_contents($p['pipes'][1]);
    fclose($p['pipes'][1]);
    fclose($p['pipes'][2]);
    $code = proc_close($p['proc']);
    if ($code === 0) {
        $succeeded++;
    }
}

$after = (float) $pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id = lb.employee_id JOIN leave_types lt ON lt.id = lb.leave_type_id WHERE e.emp_code='EMP-019' AND lt.code='ANNUAL'")->fetchColumn();
echo sprintf("Concurrent 1.0-day deductions succeeded: %d / 6 | Final balance_days = %.2f\n", $succeeded, $after);
if ($after < 0) {
    echo "[REPRODUCED] Leave balance went negative ({$after}) due to missing SELECT ... FOR UPDATE!\n";
}

echo "\n=== Reproducing v1 Missing GL Journal Transaction Rollback ===\n";
$payrollService = new PayrollService($pdo);
try {
    // 'GL-PR-2026-09' already exists in seeded gl_journal_entries, causing GL insert to fail mid-run
    $payrollService->postPayrollRun('PR-FAIL-TEST', '2026-10', [
        ['emp_code' => 'EMP-020', 'unpaid_days' => 1.0],
    ], null, 'GL-PR-2026-09');
} catch (Throwable $e) {
    echo "Caught expected GL posting failure: {$e->getMessage()}\n";
}

$orphanRun = $pdo->query("SELECT run_code, status FROM payroll_runs WHERE run_code='PR-FAIL-TEST'")->fetch();
$emp20Unpaid = (float) $pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id = lb.employee_id JOIN leave_types lt ON lt.id = lb.leave_type_id WHERE e.emp_code='EMP-020' AND lt.code='UNPAID'")->fetchColumn();
echo sprintf("Orphan payroll_run=%s, EMP-020 UNPAID balance=%.2f (not rolled back)\n", json_encode($orphanRun), $emp20Unpaid);
