<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Service;

use Dawn\PayrollLeave\Database\TransactionManager;
use Dawn\PayrollLeave\Exceptions\DuplicateRunException;
use Dawn\PayrollLeave\Exceptions\LedgerPostingException;
use Dawn\PayrollLeave\Exceptions\NotFoundException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use PDO;

/**
 * Refactored v2 PayrollService:
 * - Single atomic transaction across payroll_runs, payroll_run_items, unpaid leave_balances
 *   deductions, gl_journal_entries, gl_journal_lines, and idempotency_keys.
 * - Deterministic employee row locking (ORDER BY emp_code ASC / id ASC FOR UPDATE).
 * - Full rollback on any GL failure or leave insufficiency (zero orphan DRAFT runs).
 */
final class PayrollService
{
    private const WORKING_DAYS_PER_MONTH = 22.0;

    private readonly TransactionManager $tx;
    private readonly IdempotencyService $idempotency;
    private readonly LeaveService $leaveService;

    public function __construct(
        private readonly PDO $pdo,
        ?LeaveService $leaveService = null,
    ) {
        $this->tx = new TransactionManager($pdo);
        $this->idempotency = new IdempotencyService($pdo);
        $this->leaveService = $leaveService ?? new LeaveService($pdo);
    }

    /**
     * @param array<int, array{emp_code: string, unpaid_days?: float|int}> $adjustments
     * @return array<string, mixed>
     */
    public function postPayrollRun(
        string $runCode,
        string $periodMonth,
        array $adjustments,
        ?string $idempotencyKey = null,
        ?string $journalCodeOverride = null,
    ): array {
        $runCode = trim($runCode);
        if ($runCode === '' || !preg_match('/^\d{4}-\d{2}$/', $periodMonth)) {
            throw new ValidationException('Valid runCode and YYYY-MM periodMonth are required.');
        }
        if ($adjustments === []) {
            throw new ValidationException('Payroll run requires at least one employee adjustment row.');
        }

        $normalized = [];
        $seenEmployees = [];
        foreach ($adjustments as $adj) {
            $empCode = trim((string) ($adj['emp_code'] ?? ''));
            $unpaidDays = round((float) ($adj['unpaid_days'] ?? 0.0), 2);
            if ($empCode === '') {
                throw new ValidationException('Each adjustment requires a non-empty emp_code.');
            }
            if ($unpaidDays < 0.0 || $unpaidDays > 31.0) {
                throw new ValidationException("Invalid unpaid_days for {$empCode}: {$unpaidDays}");
            }
            if (isset($seenEmployees[$empCode])) {
                throw new ValidationException("Duplicate employee {$empCode} in payroll adjustments.");
            }
            $seenEmployees[$empCode] = true;
            $normalized[] = ['emp_code' => $empCode, 'unpaid_days' => $unpaidDays];
        }

        $journalCode = $journalCodeOverride !== null && trim($journalCodeOverride) !== ''
            ? trim($journalCodeOverride)
            : "GL-{$runCode}";

        $outcome = $this->tx->run(function (PDO $pdo) use (
            $runCode,
            $periodMonth,
            $normalized,
            $idempotencyKey,
            $journalCode
        ): array {
            return $this->idempotency->executeWithinTransaction(
                $idempotencyKey,
                [
                    'op' => 'payroll_post',
                    'run_code' => $runCode,
                    'period_month' => $periodMonth,
                    'journal_code' => $journalCode,
                    'adjustments' => $normalized,
                ],
                fn (): array => $this->executePosting($pdo, $runCode, $periodMonth, $normalized, $journalCode),
                201,
            );
        });

        $body = $outcome['body'];
        $body['replayed'] = $outcome['replayed'];
        return $body;
    }

    /**
     * @param array<int, array{emp_code: string, unpaid_days: float}> $adjustments
     * @return array<string, mixed>
     */
    private function executePosting(
        PDO $pdo,
        string $runCode,
        string $periodMonth,
        array $adjustments,
        string $journalCode,
    ): array {
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

        $dupRun = $pdo->prepare('SELECT id FROM payroll_runs WHERE run_code = ?');
        $dupRun->execute([$runCode]);
        if ($dupRun->fetch() !== false) {
            throw new DuplicateRunException("Payroll run '{$runCode}' already exists.");
        }

        $dupGl = $pdo->prepare('SELECT id FROM gl_journal_entries WHERE journal_code = ?');
        $dupGl->execute([$journalCode]);
        if ($dupGl->fetch() !== false) {
            throw new LedgerPostingException("GL journal code '{$journalCode}' already exists.");
        }

        // Deterministic employee lock ordering
        usort($adjustments, static fn (array $a, array $b): int => strcmp($a['emp_code'], $b['emp_code']));

        $empSql = 'SELECT id, emp_code, monthly_base_inr FROM employees WHERE emp_code = ? AND status = ?'
            . ($isMysql ? ' FOR UPDATE' : '');
        $empStmt = $pdo->prepare($empSql);

        $employees = [];
        $leaveBatch = [];
        foreach ($adjustments as $adj) {
            $empStmt->execute([$adj['emp_code'], 'ACTIVE']);
            $employee = $empStmt->fetch();
            if ($employee === false) {
                throw new NotFoundException("Active employee not found: {$adj['emp_code']}");
            }
            $employees[$adj['emp_code']] = $employee;
            if ($adj['unpaid_days'] > 0.0) {
                $leaveBatch[] = [
                    'emp_code' => $adj['emp_code'],
                    'leave_type' => 'UNPAID',
                    'days' => $adj['unpaid_days'],
                ];
            }
        }

        // Deduct unpaid leave within the same outer transaction (sorted + FOR UPDATE locked)
        if ($leaveBatch !== []) {
            $this->leaveService->deductLeaveBatch($leaveBatch);
        }

        $runInsert = $pdo->prepare(
            'INSERT INTO payroll_runs (run_code, period_month, status) VALUES (?, ?, ?)'
        );
        $runInsert->execute([$runCode, $periodMonth, 'DRAFT']);
        $payrollRunId = (int) $pdo->lastInsertId();

        $itemInsert = $pdo->prepare(
            'INSERT INTO payroll_run_items (payroll_run_id, employee_id, gross_inr, leave_deduction_inr, net_pay_inr)
             VALUES (?, ?, ?, ?, ?)'
        );

        $totalGross = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $lineItems = [];

        foreach ($adjustments as $adj) {
            $emp = $employees[$adj['emp_code']];
            $gross = round((float) $emp['monthly_base_inr'], 2);
            $dailyRate = $gross / self::WORKING_DAYS_PER_MONTH;
            $deduction = round($dailyRate * $adj['unpaid_days'], 2);
            $net = round($gross - $deduction, 2);

            $itemInsert->execute([$payrollRunId, (int) $emp['id'], $gross, $deduction, $net]);

            $totalGross = round($totalGross + $gross, 2);
            $totalDeduction = round($totalDeduction + $deduction, 2);
            $totalNet = round($totalNet + $net, 2);

            $lineItems[] = [
                'emp_code' => $adj['emp_code'],
                'gross_inr' => $gross,
                'leave_deduction_inr' => $deduction,
                'net_pay_inr' => $net,
            ];
        }

        // Verify double-entry GL balance invariant before inserting lines
        $totalCredits = round($totalNet + $totalDeduction, 2);
        if (abs($totalGross - $totalCredits) > 0.001) {
            throw new LedgerPostingException(
                sprintf('Unbalanced GL journal: debits=%.2f, credits=%.2f', $totalGross, $totalCredits)
            );
        }

        $glInsert = $pdo->prepare(
            'INSERT INTO gl_journal_entries (journal_code, reference_code, description, status) VALUES (?, ?, ?, ?)'
        );
        $glInsert->execute([$journalCode, $runCode, "Payroll run {$periodMonth}", 'POSTED']);
        $journalEntryId = (int) $pdo->lastInsertId();

        $lineInsert = $pdo->prepare(
            'INSERT INTO gl_journal_lines (journal_entry_id, account_code, debit_inr, credit_inr, line_memo)
             VALUES (?, ?, ?, ?, ?)'
        );
        $lineInsert->execute([$journalEntryId, 'EXP-5100', $totalGross, 0.00, "Gross salaries {$periodMonth}"]);
        $lineInsert->execute([$journalEntryId, 'LIAB-2100', 0.00, $totalNet, "Net payroll payable {$periodMonth}"]);
        if ($totalDeduction > 0.0) {
            $lineInsert->execute([$journalEntryId, 'LIAB-2200', 0.00, $totalDeduction, "Unpaid leave recovery {$periodMonth}"]);
        }

        $updateRun = $pdo->prepare(
            'UPDATE payroll_runs SET status = ?, total_gross_inr = ?, total_deduction_inr = ?, total_net_inr = ? WHERE id = ?'
        );
        $updateRun->execute(['POSTED', $totalGross, $totalDeduction, $totalNet, $payrollRunId]);

        return [
            'payroll_run_id' => $payrollRunId,
            'run_code' => $runCode,
            'journal_code' => $journalCode,
            'status' => 'POSTED',
            'total_gross_inr' => $totalGross,
            'total_deduction_inr' => $totalDeduction,
            'total_net_inr' => $totalNet,
            'items' => $lineItems,
        ];
    }
}
