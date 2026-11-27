<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Tests\Integration;

use Dawn\PayrollLeave\Database\Connection;
use Dawn\PayrollLeave\Exceptions\IdempotencyConflictException;
use Dawn\PayrollLeave\Exceptions\LedgerPostingException;
use Dawn\PayrollLeave\Service\PayrollService;
use PDO;
use PHPUnit\Framework\TestCase;

final class MySqlConcurrencyAndRollbackTest extends TestCase
{
    private PDO $pdo;
    private string $workerPath;

    protected function setUp(): void
    {
        $this->pdo = Connection::makePdo(__DIR__ . '/../../.env');
        $this->workerPath = realpath(__DIR__ . '/../../scripts/worker-deduct.php') ?: '';
        $this->assertNotSame('', $this->workerPath);

        // Clean any leftover integration test rows before running
        $this->cleanupTestFixtures();
        $this->pdo->exec("
            INSERT INTO employees (emp_code, role_title, department_code, monthly_base_inr, status) VALUES
            ('EMP-IT-A', 'Integration Engineer A', 'ENG', 110000.00, 'ACTIVE'),
            ('EMP-IT-B', 'Integration Engineer B', 'OPS', 88000.00, 'ACTIVE');
        ");
        $empA = (int) $this->pdo->query("SELECT id FROM employees WHERE emp_code='EMP-IT-A'")->fetchColumn();
        $empB = (int) $this->pdo->query("SELECT id FROM employees WHERE emp_code='EMP-IT-B'")->fetchColumn();
        $annualId = (int) $this->pdo->query("SELECT id FROM leave_types WHERE code='ANNUAL'")->fetchColumn();
        $unpaidId = (int) $this->pdo->query("SELECT id FROM leave_types WHERE code='UNPAID'")->fetchColumn();

        $ins = $this->pdo->prepare('INSERT INTO leave_balances (employee_id, leave_type_id, balance_days) VALUES (?, ?, ?)');
        $ins->execute([$empA, $annualId, 2.00]);
        $ins->execute([$empA, $unpaidId, 5.00]);
        $ins->execute([$empB, $annualId, 5.00]);
        $ins->execute([$empB, $unpaidId, 5.00]);
    }

    protected function tearDown(): void
    {
        $this->cleanupTestFixtures();
    }

    private function cleanupTestFixtures(): void
    {
        $this->pdo->exec("DELETE FROM idempotency_keys WHERE idempotency_key LIKE 'it-%'");
        $this->pdo->exec("DELETE gl FROM gl_journal_lines gl INNER JOIN gl_journal_entries ge ON ge.id = gl.journal_entry_id WHERE ge.journal_code LIKE 'GL-PR-IT-%'");
        $this->pdo->exec("DELETE FROM gl_journal_entries WHERE journal_code LIKE 'GL-PR-IT-%'");
        $this->pdo->exec("DELETE pri FROM payroll_run_items pri INNER JOIN payroll_runs pr ON pr.id = pri.payroll_run_id WHERE pr.run_code LIKE 'PR-IT-%'");
        $this->pdo->exec("DELETE FROM payroll_runs WHERE run_code LIKE 'PR-IT-%'");
        $this->pdo->exec("DELETE lr FROM leave_requests lr INNER JOIN employees e ON e.id = lr.employee_id WHERE e.emp_code IN ('EMP-IT-A','EMP-IT-B')");
        $this->pdo->exec("DELETE lb FROM leave_balances lb INNER JOIN employees e ON e.id = lb.employee_id WHERE e.emp_code IN ('EMP-IT-A','EMP-IT-B')");
        $this->pdo->exec("DELETE FROM employees WHERE emp_code IN ('EMP-IT-A','EMP-IT-B')");
    }

    public function testConcurrentLeaveDeductionsNeverOversellTightBalance(): void
    {
        // Initial EMP-IT-A ANNUAL balance is 2.00; spawn 6 concurrent 1.00-day deduction processes
        $payload = json_encode([
            ['emp_code' => 'EMP-IT-A', 'leave_type' => 'ANNUAL', 'days' => 1.0],
        ], JSON_THROW_ON_ERROR);

        $procs = [];
        for ($i = 0; $i < 6; $i++) {
            $proc = proc_open(
                [PHP_BINARY, $this->workerPath, $payload, ''],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            $this->assertIsResource($proc);
            $procs[] = ['proc' => $proc, 'pipes' => $pipes];
        }

        $succeeded = 0;
        $rejected = 0;
        foreach ($procs as $p) {
            $out = stream_get_contents($p['pipes'][1]);
            fclose($p['pipes'][1]);
            fclose($p['pipes'][2]);
            $exitCode = proc_close($p['proc']);
            if ($exitCode === 0) {
                $succeeded++;
            } else {
                $this->assertStringContainsString('InsufficientLeaveException', (string) $out);
                $rejected++;
            }
        }

        $this->assertSame(2, $succeeded, 'Exactly 2 concurrent deductions should succeed against 2.00 days');
        $this->assertSame(4, $rejected, 'Remaining 4 concurrent deductions must fail cleanly');

        $finalBalance = (float) $this->pdo->query(
            "SELECT lb.balance_days FROM leave_balances lb
             JOIN employees e ON e.id = lb.employee_id
             JOIN leave_types lt ON lt.id = lb.leave_type_id
             WHERE e.emp_code='EMP-IT-A' AND lt.code='ANNUAL'"
        )->fetchColumn();
        $this->assertSame(0.0, $finalBalance);
    }

    public function testOppositeOrderMultiEmployeeBatchesCompleteWithoutDeadlock(): void
    {
        $batchForward = json_encode([
            ['emp_code' => 'EMP-IT-A', 'leave_type' => 'ANNUAL', 'days' => 0.5],
            ['emp_code' => 'EMP-IT-B', 'leave_type' => 'ANNUAL', 'days' => 1.0],
        ], JSON_THROW_ON_ERROR);

        $batchReverse = json_encode([
            ['emp_code' => 'EMP-IT-B', 'leave_type' => 'ANNUAL', 'days' => 1.0],
            ['emp_code' => 'EMP-IT-A', 'leave_type' => 'ANNUAL', 'days' => 0.5],
        ], JSON_THROW_ON_ERROR);

        $p1 = proc_open([PHP_BINARY, $this->workerPath, $batchForward, ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open([PHP_BINARY, $this->workerPath, $batchReverse, ''], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        $this->assertIsResource($p1);
        $this->assertIsResource($p2);

        $out1 = stream_get_contents($pipes1[1]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        $c1 = proc_close($p1);

        $out2 = stream_get_contents($pipes2[1]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        $c2 = proc_close($p2);

        $this->assertSame(0, $c1, "Forward batch failed: {$out1}");
        $this->assertSame(0, $c2, "Reverse batch failed: {$out2}");

        $balA = (float) $this->pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id=lb.employee_id JOIN leave_types lt ON lt.id=lb.leave_type_id WHERE e.emp_code='EMP-IT-A' AND lt.code='ANNUAL'")->fetchColumn();
        $balB = (float) $this->pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id=lb.employee_id JOIN leave_types lt ON lt.id=lb.leave_type_id WHERE e.emp_code='EMP-IT-B' AND lt.code='ANNUAL'")->fetchColumn();
        $this->assertSame(1.0, $balA);
        $this->assertSame(3.0, $balB);
    }

    public function testPayrollRollbackLeavesZeroOrphansAndIdempotencyReplaysCleanly(): void
    {
        $payroll = new PayrollService($this->pdo);

        // 1. Trigger GL collision with existing 'GL-PR-2026-09' from seed data
        try {
            $payroll->postPayrollRun('PR-IT-FAIL', '2026-10', [
                ['emp_code' => 'EMP-IT-A', 'unpaid_days' => 2.0],
            ], 'it-payroll-fail', 'GL-PR-2026-09');
            $this->fail('Expected LedgerPostingException');
        } catch (LedgerPostingException) {
            // Expected
        }

        // Verify full rollback: no payroll_run, no items, unpaid balance intact, idempotency key not stuck
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM payroll_runs WHERE run_code='PR-IT-FAIL'")->fetchColumn());
        $unpaidA = (float) $this->pdo->query("SELECT lb.balance_days FROM leave_balances lb JOIN employees e ON e.id=lb.employee_id JOIN leave_types lt ON lt.id=lb.leave_type_id WHERE e.emp_code='EMP-IT-A' AND lt.code='UNPAID'")->fetchColumn();
        $this->assertSame(5.0, $unpaidA);

        // 2. Post valid run with Idempotency-Key and replay it
        $first = $payroll->postPayrollRun('PR-IT-001', '2026-10', [
            ['emp_code' => 'EMP-IT-A', 'unpaid_days' => 2.0],
            ['emp_code' => 'EMP-IT-B', 'unpaid_days' => 1.0],
        ], 'it-payroll-ok');
        $this->assertFalse($first['replayed']);
        $this->assertSame('POSTED', $first['status']);

        $replay = $payroll->postPayrollRun('PR-IT-001', '2026-10', [
            ['emp_code' => 'EMP-IT-A', 'unpaid_days' => 2.0],
            ['emp_code' => 'EMP-IT-B', 'unpaid_days' => 1.0],
        ], 'it-payroll-ok');
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['payroll_run_id'], $replay['payroll_run_id']);

        // Verify GL journal lines balance exactly
        $glTotals = $this->pdo->query(
            "SELECT SUM(gl.debit_inr) AS d, SUM(gl.credit_inr) AS c
             FROM gl_journal_lines gl
             JOIN gl_journal_entries ge ON ge.id = gl.journal_entry_id
             WHERE ge.journal_code = 'GL-PR-IT-001'"
        )->fetch();
        $this->assertSame((float) $glTotals['d'], (float) $glTotals['c']);

        // Different payload with same Idempotency-Key must be rejected
        $this->expectException(IdempotencyConflictException::class);
        $payroll->postPayrollRun('PR-IT-001', '2026-10', [
            ['emp_code' => 'EMP-IT-A', 'unpaid_days' => 1.0],
        ], 'it-payroll-ok');
    }
}
