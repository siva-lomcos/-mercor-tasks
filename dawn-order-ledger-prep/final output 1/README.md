# payroll-leave-v2 (final output 1)

Refactored PHP 8 + PDO MySQL (`pdo_mysql`) ERP payroll and leave-balance module.

## Key Fixes Over v1
- **Pessimistic Row Locking & Deterministic Lock Order**: `LeaveService::deductLeaveBatch()` and `PayrollService::postPayrollRun()` acquire `SELECT ... FOR UPDATE` locks sorted deterministically by primary key/code to prevent overselling and AB-BA deadlocks.
- **Single Atomic Transactions & Full Rollback**: `TransactionManager::run()` wraps leave deductions, payroll run items, GL journal headers, and balanced double-entry journal lines in one MySQL transaction (`BEGIN` / `COMMIT` / `ROLLBACK`) with transient deadlock retry.
- **Idempotency Enforcement**: `IdempotencyService` stores SHA-256 request hashes and cached responses in `idempotency_keys`, replaying cached responses on retries and rejecting mismatched payloads (`422`).
- **Automated Unit + Integration + Multi-Process Concurrency Tests + CI**: `phpunit.xml` runs both `Unit` and `Integration` suites; `.github/workflows/ci.yml` spins up MySQL 8.4 and executes lint + full test suites.

## Quick Start

```bash
cp .env.example .env
composer install
php scripts/init-db.php "../input 2.sql"
composer lint
composer test
php -S 127.0.0.1:8080 -t public
```

## Endpoints

- `GET /health`
- `GET /api/employees`
- `GET /api/leave/balances`
- `GET /api/leave/balances/{empCode}`
- `POST /api/leave/deduct` (supports `Idempotency-Key` header)
- `GET /api/payroll/runs`
- `GET /api/payroll/runs/{runCode}`
- `POST /api/payroll/post` (supports `Idempotency-Key` header)
- `GET /api/gl/journals/{journalCode}`
