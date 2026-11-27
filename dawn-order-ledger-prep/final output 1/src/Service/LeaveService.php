<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Service;

use Dawn\PayrollLeave\Database\TransactionManager;
use Dawn\PayrollLeave\Exceptions\InsufficientLeaveException;
use Dawn\PayrollLeave\Exceptions\NotFoundException;
use Dawn\PayrollLeave\Exceptions\ValidationException;
use PDO;

/**
 * Refactored v2 LeaveService:
 * - Wraps multi-row leave deductions in an atomic transaction.
 * - Acquires pessimistic row locks (SELECT ... FOR UPDATE) in deterministic ascending
 *   balance_id order to prevent overselling and eliminate lock-order deadlocks.
 * - Enforces Idempotency-Key deduplication via idempotency_keys.
 */
final class LeaveService
{
    private readonly TransactionManager $tx;
    private readonly IdempotencyService $idempotency;

    public function __construct(private readonly PDO $pdo)
    {
        $this->tx = new TransactionManager($pdo);
        $this->idempotency = new IdempotencyService($pdo);
    }

    /**
     * @param array<int, array{emp_code: string, leave_type: string, days: float|int, request_code?: string}> $items
     * @return array{replayed?: bool, deducted: array<int, array<string, mixed>>}
     */
    public function deductLeaveBatch(array $items, ?string $idempotencyKey = null): array
    {
        if ($items === []) {
            throw new ValidationException('At least one leave deduction item is required.');
        }

        $normalized = [];
        foreach ($items as $idx => $item) {
            $empCode = trim((string) ($item['emp_code'] ?? ''));
            $leaveType = trim((string) ($item['leave_type'] ?? ''));
            $days = round((float) ($item['days'] ?? 0), 2);

            if ($empCode === '' || $leaveType === '') {
                throw new ValidationException('emp_code and leave_type are required for each item.');
            }
            if ($days <= 0.0) {
                throw new ValidationException('days must be greater than zero.');
            }

            $normalized[] = [
                'seq' => $idx,
                'emp_code' => $empCode,
                'leave_type' => $leaveType,
                'days' => $days,
                'request_code' => isset($item['request_code']) && trim((string) $item['request_code']) !== ''
                    ? trim((string) $item['request_code'])
                    : ('LR-' . bin2hex(random_bytes(5))),
            ];
        }

        $outcome = $this->tx->run(function (PDO $pdo) use ($normalized, $idempotencyKey): array {
            return $this->idempotency->executeWithinTransaction(
                $idempotencyKey,
                ['op' => 'leave_deduct', 'items' => array_map(
                    static fn (array $i): array => [
                        'emp_code' => $i['emp_code'],
                        'leave_type' => $i['leave_type'],
                        'days' => $i['days'],
                    ],
                    $normalized
                )],
                fn (): array => $this->applyDeductionsLocked($pdo, $normalized),
                200,
            );
        });

        $body = $outcome['body'];
        $body['replayed'] = $outcome['replayed'];
        return $body;
    }

    /**
     * @param array<int, array{seq: int, emp_code: string, leave_type: string, days: float, request_code: string}> $items
     * @return array{deducted: array<int, array<string, mixed>>}
     */
    private function applyDeductionsLocked(PDO $pdo, array $items): array
    {
        $isMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

        // Step 1: Resolve primary keys (balance_id, employee_id, leave_type_id) without locking yet
        $resolved = [];
        foreach ($items as $item) {
            $lookup = $pdo->prepare(
                'SELECT lb.id AS balance_id, lb.employee_id, lb.leave_type_id
                 FROM leave_balances lb
                 INNER JOIN employees e ON e.id = lb.employee_id
                 INNER JOIN leave_types lt ON lt.id = lb.leave_type_id
                 WHERE e.emp_code = ? AND lt.code = ? AND e.status = ?'
            );
            $lookup->execute([$item['emp_code'], $item['leave_type'], 'ACTIVE']);
            $meta = $lookup->fetch();

            if ($meta === false) {
                throw new NotFoundException(
                    sprintf('Active leave balance not found for %s / %s', $item['emp_code'], $item['leave_type'])
                );
            }

            $resolved[] = $item + [
                'balance_id' => (int) $meta['balance_id'],
                'employee_id' => (int) $meta['employee_id'],
                'leave_type_id' => (int) $meta['leave_type_id'],
            ];
        }

        // Step 2: Sort deterministically by balance_id ASC to prevent AB-BA deadlocks
        usort($resolved, static fn (array $a, array $b): int => $a['balance_id'] <=> $b['balance_id']);

        // Aggregate required days per balance_id in case multiple items target the same balance
        $totalsByBalance = [];
        foreach ($resolved as $entry) {
            $bid = $entry['balance_id'];
            $totalsByBalance[$bid] = round(($totalsByBalance[$bid] ?? 0.0) + $entry['days'], 2);
        }

        // Step 3: Lock each unique leave_balances row in ascending balance_id order
        $lockSql = 'SELECT id, balance_days FROM leave_balances WHERE id = ?' . ($isMysql ? ' FOR UPDATE' : '');
        $lockStmt = $pdo->prepare($lockSql);

        $availableByBalance = [];
        foreach (array_keys($totalsByBalance) as $balanceId) {
            $lockStmt->execute([$balanceId]);
            $locked = $lockStmt->fetch();
            if ($locked === false) {
                throw new NotFoundException("Leave balance ID {$balanceId} not found during lock.");
            }
            $availableByBalance[$balanceId] = round((float) $locked['balance_days'], 2);
        }

        // Step 4: Validate all balances before any mutation
        foreach ($resolved as $entry) {
            $bid = $entry['balance_id'];
            $available = $availableByBalance[$bid];
            $needed = $totalsByBalance[$bid];
            if ($available < $needed) {
                throw new InsufficientLeaveException(
                    sprintf(
                        'Insufficient %s leave for %s: available=%.2f, requested=%.2f',
                        $entry['leave_type'],
                        $entry['emp_code'],
                        $available,
                        $needed
                    )
                );
            }
        }

        // Step 5: Apply updates & insert leave_requests inside the active transaction
        $updateStmt = $pdo->prepare(
            'UPDATE leave_balances SET balance_days = ROUND(balance_days - ?, 2) WHERE id = ?'
        );
        $insertStmt = $pdo->prepare(
            'INSERT INTO leave_requests (request_code, employee_id, leave_type_id, days_requested, status)
             VALUES (?, ?, ?, ?, ?)'
        );

        $resultsBySeq = [];
        foreach ($resolved as $entry) {
            $updateStmt->execute([$entry['days'], $entry['balance_id']]);
            $insertStmt->execute([
                $entry['request_code'],
                $entry['employee_id'],
                $entry['leave_type_id'],
                $entry['days'],
                'APPROVED',
            ]);

            $resultsBySeq[$entry['seq']] = [
                'request_code' => $entry['request_code'],
                'emp_code' => $entry['emp_code'],
                'leave_type' => $entry['leave_type'],
                'days_deducted' => $entry['days'],
                'status' => 'APPROVED',
            ];
        }

        ksort($resultsBySeq);
        return ['deducted' => array_values($resultsBySeq)];
    }
}
