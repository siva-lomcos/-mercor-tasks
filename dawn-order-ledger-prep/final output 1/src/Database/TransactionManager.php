<?php

declare(strict_types=1);

namespace Dawn\PayrollLeave\Database;

use PDO;
use PDOException;
use Throwable;

/**
 * Executes database work inside a single atomic transaction with deadlock/lock-wait retry.
 */
final class TransactionManager
{
    private const MAX_RETRIES = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function run(callable $callback): mixed
    {
        // Participate in an existing outer transaction so nested calls roll back atomically together
        if ($this->pdo->inTransaction()) {
            return $callback($this->pdo);
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            $this->pdo->beginTransaction();

            try {
                $result = $callback($this->pdo);
                $this->pdo->commit();
                return $result;
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                if ($attempt < self::MAX_RETRIES && $this->isTransientLockError($e)) {
                    usleep(random_int(10000, 35000));
                    continue;
                }

                throw $e;
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    private function isTransientLockError(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // MySQL 1213 = ER_LOCK_DEADLOCK, 1205 = ER_LOCK_WAIT_TIMEOUT, SQLSTATE 40001
        return $sqlState === '40001' || $driverCode === 1213 || $driverCode === 1205;
    }
}
