<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Service;

use Dawn\PayrollLeave\Exceptions\InsufficientLeaveException;
use Dawn\PayrollLeave\Exceptions\NotFoundException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use PDO;

/**
 * Legacy v1 LeaveService.
 *
 * INTENTIONAL BROWNFIELD FLAWS:
 * 1. Reads leave_balances without SELECT ... FOR UPDATE (race condition on concurrent requests).
 * 2. Processes employee items in unsorted caller-supplied order (deadlock risk once locked).
 * 3. No atomic transaction across multiple leave deductions + leave_requests inserts.
 * 4. Ignores Idempotency-Key retries.
 */
final class LeaveService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<int, array{emp_code: string, leave_type: string, days: float|int, request_code?: string}> $items
     * @return array{deducted: array<int, array<string, mixed>>}
     */
    public function deductLeaveBatch(array $items, ?string $idempotencyKey = null): array
    {
        if ($items === []) {
            throw new ValidationException('At least one leave deduction item is required.');
        }

        foreach ($items as $item) {
            if (empty($item['emp_code']) || empty($item['leave_type'])) {
                throw new ValidationException('emp_code and leave_type are required for each item.');
            }
            if (!isset($item['days']) || (float) $item['days'] <= 0.0) {
                throw new ValidationException('days must be greater than zero.');
            }
        }

        // BUG: Idempotency-Key is never checked or persisted in idempotency_keys.
        unset($idempotencyKey);

        // Step 1: Read balances without FOR UPDATE in unsorted caller order
        $resolved = [];
        foreach ($items as $item) {
            $stmt = $this->pdo->prepare(
                'SELECT lb.id AS balance_id, lb.employee_id, lb.leave_type_id, lb.balance_days
                 FROM leave_balances lb
                 INNER JOIN employees e ON e.id = lb.employee_id
                 INNER JOIN leave_types lt ON lt.id = lb.leave_type_id
                 WHERE e.emp_code = ? AND lt.code = ?'
            );
            $stmt->execute([$item['emp_code'], $item['leave_type']]);
            $row = $stmt->fetch();

            if ($row === false) {
                throw new NotFoundException(
                    sprintf('Leave balance not found for %s / %s', $item['emp_code'], $item['leave_type'])
                );
            }

            $requestedDays = round((float) $item['days'], 2);
            $availableDays = round((float) $row['balance_days'], 2);
            if ($availableDays < $requestedDays) {
                throw new InsufficientLeaveException(
                    sprintf(
                        'Insufficient %s leave for %s: available=%.2f, requested=%.2f',
                        $item['leave_type'],
                        $item['emp_code'],
                        $availableDays,
                        $requestedDays
                    )
                );
            }

            $resolved[] = [
                'balance_id' => (int) $row['balance_id'],
                'employee_id' => (int) $row['employee_id'],
                'leave_type_id' => (int) $row['leave_type_id'],
                'emp_code' => $item['emp_code'],
                'leave_type' => $item['leave_type'],
                'days' => $requestedDays,
                'request_code' => $item['request_code'] ?? ('LR-' . bin2hex(random_bytes(5))),
            ];
        }

        // Legacy validation/audit latency widens the check-then-act race window
        usleep(25000);

        // Step 2: Mutate balances and insert leave_requests without transaction/rollback
        $results = [];
        foreach ($resolved as $entry) {
            $update = $this->pdo->prepare(
                'UPDATE leave_balances SET balance_days = balance_days - ? WHERE id = ?'
            );
            $update->execute([$entry['days'], $entry['balance_id']]);

            $insert = $this->pdo->prepare(
                'INSERT INTO leave_requests (request_code, employee_id, leave_type_id, days_requested, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $entry['request_code'],
                $entry['employee_id'],
                $entry['leave_type_id'],
                $entry['days'],
                'APPROVED',
            ]);

            $results[] = [
                'request_code' => $entry['request_code'],
                'emp_code' => $entry['emp_code'],
                'leave_type' => $entry['leave_type'],
                'days_deducted' => $entry['days'],
                'status' => 'APPROVED',
            ];
        }

        return ['deducted' => $results];
    }
}
