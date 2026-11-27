<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Service;

use Dawn\PayrollLeave\Exceptions\NotFoundException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use PDO;

/**
 * Legacy v1 PayrollService.
 *
 * INTENTIONAL BROWNFIELD FLAWS:
 * 1. Auto-committed queries without BEGIN / COMMIT / ROLLBACK across payroll_runs,
 *    payroll_run_items, leave_balances, gl_journal_entries, and gl_journal_lines.
 * 2. When GL posting fails mid-run, payroll_runs stays in DRAFT and partial
 *    payroll_run_items / leave deductions remain persisted.
 * 3. Does not enforce Idempotency-Key deduplication.
 */
final class PayrollService
{
    private const WORKING_DAYS_PER_MONTH = 22.0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?LeaveService $leaveService = null,
    ) {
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
        if (trim($runCode) === '' || !preg_match('/^\d{4}-\d{2}$/', $periodMonth)) {
            throw new ValidationException('Valid runCode and YYYY-MM periodMonth are required.');
        }
        if ($adjustments === []) {
            throw new ValidationException('Payroll run requires at least one employee adjustment row.');
        }

        unset($idempotencyKey); // BUG: Not checked or persisted.

        $leaveSvc = $this->leaveService ?? new LeaveService($this->pdo);

        // BUG: Inserted immediately in auto-commit mode (no outer transaction)
        $runStmt = $this->pdo->prepare(
            'INSERT INTO payroll_runs (run_code, period_month, status) VALUES (?, ?, ?)'
        );
        $runStmt->execute([$runCode, $periodMonth, 'DRAFT']);
        $payrollRunId = (int) $this->pdo->lastInsertId();

        $totalGross = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $lineItems = [];

        foreach ($adjustments as $adj) {
            $empCode = (string) ($adj['emp_code'] ?? '');
            $unpaidDays = round((float) ($adj['unpaid_days'] ?? 0.0), 2);

            $empStmt = $this->pdo->prepare(
                'SELECT id, emp_code, monthly_base_inr FROM employees WHERE emp_code = ? AND status = ?'
            );
            $empStmt->execute([$empCode, 'ACTIVE']);
            $employee = $empStmt->fetch();

            if ($employee === false) {
                throw new NotFoundException("Active employee not found: {$empCode}");
            }

            if ($unpaidDays > 0.0) {
                $leaveSvc->deductLeaveBatch([
                    [
                        'emp_code' => $empCode,
                        'leave_type' => 'UNPAID',
                        'days' => $unpaidDays,
                    ],
                ]);
            }

            $gross = round((float) $employee['monthly_base_inr'], 2);
            $dailyRate = $gross / self::WORKING_DAYS_PER_MONTH;
            $deduction = round($dailyRate * $unpaidDays, 2);
            $net = round($gross - $deduction, 2);

            $itemStmt = $this->pdo->prepare(
                'INSERT INTO payroll_run_items (payroll_run_id, employee_id, gross_inr, leave_deduction_inr, net_pay_inr)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $itemStmt->execute([$payrollRunId, (int) $employee['id'], $gross, $deduction, $net]);

            $totalGross = round($totalGross + $gross, 2);
            $totalDeduction = round($totalDeduction + $deduction, 2);
            $totalNet = round($totalNet + $net, 2);

            $lineItems[] = [
                'emp_code' => $empCode,
                'gross_inr' => $gross,
                'leave_deduction_inr' => $deduction,
                'net_pay_inr' => $net,
            ];
        }

        // BUG: If GL journal insertion fails below, payroll_runs + payroll_run_items + leave deductions are orphaned!
        $journalCode = $journalCodeOverride ?? ("GL-{$runCode}");
        $glStmt = $this->pdo->prepare(
            'INSERT INTO gl_journal_entries (journal_code, reference_code, description, status) VALUES (?, ?, ?, ?)'
        );
        $glStmt->execute([$journalCode, $runCode, "Payroll run {$periodMonth}", 'POSTED']);
        $journalEntryId = (int) $this->pdo->lastInsertId();

        $lineInsert = $this->pdo->prepare(
            'INSERT INTO gl_journal_lines (journal_entry_id, account_code, debit_inr, credit_inr, line_memo)
             VALUES (?, ?, ?, ?, ?)'
        );
        $lineInsert->execute([$journalEntryId, 'EXP-5100', $totalGross, 0.00, "Gross salaries {$periodMonth}"]);
        $lineInsert->execute([$journalEntryId, 'LIAB-2100', 0.00, $totalNet, "Net payroll payable {$periodMonth}"]);
        if ($totalDeduction > 0.0) {
            $lineInsert->execute([$journalEntryId, 'LIAB-2200', 0.00, $totalDeduction, "Unpaid leave recovery {$periodMonth}"]);
        }

        $updateRun = $this->pdo->prepare(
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
