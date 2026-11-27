<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Tests\Unit;

use Dawn\PayrollLeave\Exceptions\IdempotencyConflictException;
use Dawn\PayrollLeave\Exceptions\InsufficientLeaveException;
use Dawn\PayrollLeave\Exceptions\LedgerPostingException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use Dawn\PayrollLeave\Service\LeaveService;
use Dawn\PayrollLeave\Service\PayrollService;
use PDO;
use PHPUnit\Framework\TestCase;

final class LeaveAndPayrollServiceTest extends TestCase
{
    private function createSqliteSchema(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $pdo->exec('
            CREATE TABLE employees (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                emp_code TEXT NOT NULL UNIQUE,
                role_title TEXT NOT NULL,
                department_code TEXT NOT NULL,
                monthly_base_inr REAL NOT NULL,
                status TEXT NOT NULL DEFAULT "ACTIVE"
            );
            CREATE TABLE leave_types (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                paid INTEGER NOT NULL DEFAULT 1
            );
            CREATE TABLE leave_balances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                employee_id INTEGER NOT NULL,
                leave_type_id INTEGER NOT NULL,
                balance_days REAL NOT NULL
            );
            CREATE TABLE leave_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_code TEXT NOT NULL UNIQUE,
                employee_id INTEGER NOT NULL,
                leave_type_id INTEGER NOT NULL,
                days_requested REAL NOT NULL,
                status TEXT NOT NULL
            );
            CREATE TABLE payroll_runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                run_code TEXT NOT NULL UNIQUE,
                period_month TEXT NOT NULL,
                status TEXT NOT NULL,
                total_gross_inr REAL DEFAULT 0,
                total_deduction_inr REAL DEFAULT 0,
                total_net_inr REAL DEFAULT 0
            );
            CREATE TABLE payroll_run_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                payroll_run_id INTEGER NOT NULL,
                employee_id INTEGER NOT NULL,
                gross_inr REAL NOT NULL,
                leave_deduction_inr REAL NOT NULL,
                net_pay_inr REAL NOT NULL
            );
            CREATE TABLE gl_journal_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                journal_code TEXT NOT NULL UNIQUE,
                reference_code TEXT NOT NULL,
                description TEXT NOT NULL,
                status TEXT NOT NULL
            );
            CREATE TABLE gl_journal_lines (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                journal_entry_id INTEGER NOT NULL,
                account_code TEXT NOT NULL,
                debit_inr REAL NOT NULL,
                credit_inr REAL NOT NULL,
                line_memo TEXT NOT NULL
            );
            CREATE TABLE idempotency_keys (
                idempotency_key TEXT PRIMARY KEY,
                request_hash TEXT NOT NULL,
                status_code INTEGER NULL,
                response_json TEXT NULL
            );
        ');

        $pdo->exec("
            INSERT INTO employees (id, emp_code, role_title, department_code, monthly_base_inr, status)
            VALUES (1, 'EMP-001', 'Backend Engineer 01', 'ENG', 110000.00, 'ACTIVE');
            INSERT INTO leave_types (id, code, name, paid)
            VALUES (1, 'ANNUAL', 'Annual Leave', 1), (2, 'UNPAID', 'Unpaid Leave', 0);
            INSERT INTO leave_balances (employee_id, leave_type_id, balance_days)
            VALUES (1, 1, 5.00), (1, 2, 10.00);
            INSERT INTO gl_journal_entries (journal_code, reference_code, description, status)
            VALUES ('GL-EXISTING', 'PR-OLD', 'Existing entry', 'POSTED');
        ");

        return $pdo;
    }

    public function testRejectsEmptyLeaveDeductionBatch(): void
    {
        $service = new LeaveService($this->createSqliteSchema());
        $this->expectException(ValidationException::class);
        $service->deductLeaveBatch([]);
    }

    public function testRejectsInsufficientLeaveBalanceAndAggregatesDuplicateBatchLines(): void
    {
        $pdo = $this->createSqliteSchema();
        $service = new LeaveService($pdo);

        // Two lines of 3.0 days for the same balance (total 6.0 > 5.0 available) must both roll back
        $this->expectException(InsufficientLeaveException::class);
        $service->deductLeaveBatch([
            ['emp_code' => 'EMP-001', 'leave_type' => 'ANNUAL', 'days' => 3.0],
            ['emp_code' => 'EMP-001', 'leave_type' => 'ANNUAL', 'days' => 3.0],
        ]);
    }

    public function testEnforcesIdempotencyReplayAndConflictRejection(): void
    {
        $pdo = $this->createSqliteSchema();
        $service = new LeaveService($pdo);

        $first = $service->deductLeaveBatch([
            ['emp_code' => 'EMP-001', 'leave_type' => 'ANNUAL', 'days' => 2.0, 'request_code' => 'LR-IDEM-1'],
        ], 'key-leave-1');
        $this->assertFalse($first['replayed']);

        $replay = $service->deductLeaveBatch([
            ['emp_code' => 'EMP-001', 'leave_type' => 'ANNUAL', 'days' => 2.0, 'request_code' => 'LR-IDEM-2'],
        ], 'key-leave-1');
        $this->assertTrue($replay['replayed']);
        $this->assertSame('LR-IDEM-1', $replay['deducted'][0]['request_code']);

        $remaining = (float) $pdo->query('SELECT balance_days FROM leave_balances WHERE employee_id = 1 AND leave_type_id = 1')->fetchColumn();
        $this->assertSame(3.0, $remaining);

        $this->expectException(IdempotencyConflictException::class);
        $service->deductLeaveBatch([
            ['emp_code' => 'EMP-001', 'leave_type' => 'ANNUAL', 'days' => 1.0],
        ], 'key-leave-1');
    }

    public function testPostsPayrollRunAtomicallyAndRollsBackOnGlCollision(): void
    {
        $pdo = $this->createSqliteSchema();
        $service = new PayrollService($pdo);

        try {
            $service->postPayrollRun('PR-FAIL', '2026-10', [
                ['emp_code' => 'EMP-001', 'unpaid_days' => 2.0],
            ], null, 'GL-EXISTING');
            $this->fail('Expected LedgerPostingException');
        } catch (LedgerPostingException) {
            // Expected collision
        }

        // Everything must be rolled back atomically
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM payroll_runs WHERE run_code = 'PR-FAIL'")->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM payroll_run_items')->fetchColumn());
        $this->assertSame(10.0, (float) $pdo->query('SELECT balance_days FROM leave_balances WHERE employee_id = 1 AND leave_type_id = 2')->fetchColumn());

        // Now post cleanly
        $ok = $service->postPayrollRun('PR-OK', '2026-10', [
            ['emp_code' => 'EMP-001', 'unpaid_days' => 2.0],
        ]);
        $this->assertSame('POSTED', $ok['status']);
        $this->assertSame(110000.0, $ok['total_gross_inr']);
        $this->assertSame(10000.0, $ok['total_deduction_inr']);
        $this->assertSame(100000.0, $ok['total_net_inr']);
    }
}
