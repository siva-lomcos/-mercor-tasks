<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Service;

use Dawn\PayrollLeave\Exceptions\IdempotencyConflictException;
use PDO;

/**
 * Atomic idempotency helper operating inside an active database transaction.
 */
final class IdempotencyService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $requestPayload
     * @param callable(): array<string, mixed> $operation
     * @return array{replayed: bool, status_code: int, body: array<string, mixed>}
     */
    public function executeWithinTransaction(
        ?string $idempotencyKey,
        array $requestPayload,
        callable $operation,
        int $successStatusCode = 200,
    ): array {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            return [
                'replayed' => false,
                'status_code' => $successStatusCode,
                'body' => $operation(),
            ];
        }

        $key = trim($idempotencyKey);
        $requestHash = hash('sha256', json_encode($requestPayload, JSON_THROW_ON_ERROR));
        $isMysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

        $claimSql = $isMysql
            ? 'INSERT IGNORE INTO idempotency_keys (idempotency_key, request_hash) VALUES (?, ?)'
            : 'INSERT OR IGNORE INTO idempotency_keys (idempotency_key, request_hash) VALUES (?, ?)';
        $claim = $this->pdo->prepare($claimSql);
        $claim->execute([$key, $requestHash]);

        $selectSql = 'SELECT request_hash, status_code, response_json FROM idempotency_keys WHERE idempotency_key = ?'
            . ($isMysql ? ' FOR UPDATE' : '');
        $select = $this->pdo->prepare($selectSql);
        $select->execute([$key]);
        $row = $select->fetch();

        if ($row === false) {
            throw new IdempotencyConflictException('Failed to claim idempotency key.');
        }

        if ($row['request_hash'] !== $requestHash) {
            throw new IdempotencyConflictException(
                "Idempotency-Key '{$key}' was already used with a different request payload."
            );
        }

        if ($row['status_code'] !== null && $row['response_json'] !== null) {
            $decoded = json_decode((string) $row['response_json'], true, 512, JSON_THROW_ON_ERROR);
            return [
                'replayed' => true,
                'status_code' => (int) $row['status_code'],
                'body' => is_array($decoded) ? $decoded : [],
            ];
        }

        $body = $operation();

        $save = $this->pdo->prepare(
            'UPDATE idempotency_keys SET status_code = ?, response_json = ? WHERE idempotency_key = ?'
        );
        $save->execute([
            $successStatusCode,
            json_encode($body, JSON_THROW_ON_ERROR),
            $key,
        ]);

        return [
            'replayed' => false,
            'status_code' => $successStatusCode,
            'body' => $body,
        ];
    }
}
