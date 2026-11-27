# ERP Payroll & Leave-Balance Refactoring — Test Report & Release Runbook

## 1. Executive Summary

This report documents the concurrency, transaction-atomicity, idempotency, and CI fixes applied to the PHP 8 / PDO MySQL ERP payroll and leave-balance module (`payroll-leave-v1` &rarr; `final output 1`). All synthetic fixtures use non-PII identifiers (`EMP-001`–`EMP-020`, `PR-2026-07`–`PR-2026-09`) and INR amounts.

---

## 2. Root Causes Identified in `v1` (`input 1.zip`)

1. **Leave-Deduction Check-Then-Act Race & Unsorted Lock Order**
   - **Location**: `src/Service/LeaveService.php` (`LeaveService::deductLeaveBatch`)
   - **Cause**: `SELECT ... FROM leave_balances` ran without `SELECT ... FOR UPDATE` and outside any transaction, reading balances in caller-supplied order before deducting with separate `UPDATE` queries.
   - **Reproduced impact**: Running `php scripts/reproduce-flaws.php` against `EMP-019` (initial `ANNUAL` `balance_days = 2.00`) with 6 parallel PHP processes requesting `1.00` day each allowed **6 / 6** requests to succeed, driving `balance_days` to **`-4.00`**.

2. **Missing Atomic GL Transaction Rollback**
   - **Location**: `src/Service/PayrollService.php` (`PayrollService::postPayrollRun`)
   - **Cause**: Statements executed in auto-commit mode without `PDO::beginTransaction()` / `rollBack()`. `payroll_runs` (`DRAFT`), `payroll_run_items`, and `UNPAID` leave deductions were committed before `gl_journal_entries` / `gl_journal_lines` inserts.
   - **Reproduced impact**: Colliding on existing `GL-PR-2026-09` threw `SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'GL-PR-2026-09' for key 'gl_journal_entries.journal_code'`, leaving `PR-FAIL-TEST` orphaned in `status = 'DRAFT'` and `EMP-020` `UNPAID` `balance_days` reduced to `1.00`.

3. **Missing Idempotency Key Enforcement & Incomplete CI**
   - **Locations**: `src/Service/LeaveService.php`, `src/Service/PayrollService.php`, `.github/workflows/ci.yml`
   - **Cause**: `Idempotency-Key` parameters were unset/ignored without querying or persisting `idempotency_keys`; `.github/workflows/ci.yml` had no MySQL service container and ran unit tests only.

---

## 3. Remediation Implemented (`final output 1/`)

- **`src/Database/TransactionManager.php`**: `TransactionManager::run()` wraps outer database work in `beginTransaction()` / `commit()` / `rollBack()`, participates cleanly in nested calls (`inTransaction()`), and retries transient MySQL lock errors (`SQLSTATE 40001`, driver error `1213` / `1205`) up to 3 attempts.
- **`src/Service/LeaveService.php`**:
  - Aggregates duplicate `(emp_code, leave_type)` lines within a batch.
  - Resolves `balance_id` values, sorts entries deterministically by `balance_id` ascending to prevent AB-BA deadlocks, and acquires `SELECT id, balance_days FROM leave_balances WHERE id = ? FOR UPDATE` locks before validating and updating balances.
- **`src/Service/PayrollService.php`**:
  - Executes `payroll_runs`, `payroll_run_items`, unpaid leave deductions via `LeaveService`, `gl_journal_entries`, balanced `gl_journal_lines` (`EXP-5100` debit = `LIAB-2100` credit + `LIAB-2200` credit), and final `POSTED` status update inside one atomic `TransactionManager::run()` boundary.
- **`src/Service/IdempotencyService.php`**:
  - Uses `idempotency_keys` (`INSERT IGNORE` + `SELECT ... FOR UPDATE` + SHA-256 `request_hash`) inside the active transaction to replay cached responses on matching retries, reject mismatched payloads (`IdempotencyConflictException` / HTTP `422`), and roll back uncommitted claims on failure.
- **`.github/workflows/ci.yml`**:
  - Provisions a `mysql:8.4` service container with health checks, runs `composer lint` (`php -l`), executes `php scripts/init-db.php` (applying `schema.sql` and `migrations/001_add_idempotency_keys.sql`), and runs both `Unit` and `Integration` PHPUnit suites (`composer test`).

---

## 4. Verification Results

Verified locally on PHP `8.5.10`, MySQL `26.7.0`, and PHPUnit `11.5.58`:

| Check | Scope & Command | Result |
|---|---|---|
| Baseline `v1` lint & unit tests | `composer lint && composer test` in `payroll-leave-v1/` | Passed (`10` PHP files linted; `OK (4 tests, 9 assertions)`) |
| Baseline `v1` HTTP `GET` smoke checks | `php -S 127.0.0.1:18081 -t public` (`7` `GET` routes) | Passed (`200` on `/health`, `/api/employees`, `/api/leave/balances`, `/api/leave/balances/EMP-019`, `/api/payroll/runs`, `/api/payroll/runs/PR-2026-09`, `/api/gl/journals/GL-PR-2026-09`) |
| Baseline `v1` flaw reproduction | `php scripts/reproduce-flaws.php` against `payroll_leave` | Confirmed negative balance (`-4.00`) and orphan `DRAFT` payroll run (`PR-FAIL-TEST`) |
| Refactored `v2` syntax lint | `composer lint` in `final output 1/` | Passed (`16` PHP files, zero syntax errors) |
| Refactored `v2` schema & seed | `php scripts/init-db.php "../input 2.sql"` | Applied `schema.sql`, `001_add_idempotency_keys.sql`, and seed data cleanly |
| Refactored `v2` Unit & Integration suites | `composer test` in `final output 1/` | **Passed (`OK (7 tests, 44 assertions)`)** |
| Refactored `v2` HTTP API smoke checks | `php -S 127.0.0.1:18080 -t public` (`9` routes) | Passed (`200` on all `GET` routes + `POST /api/leave/deduct`; `201` on `POST /api/payroll/post`) |

### Integration & Concurrency Scenarios Covered (`tests/Integration/MySqlConcurrencyAndRollbackTest.php`)
- `testConcurrentLeaveDeductionsNeverOversellTightBalance`: 6 concurrent PHP child processes (`scripts/worker-deduct.php`) deducting `1.00` day from `2.00` available days &rarr; exactly **2** succeeded, **4** threw `InsufficientLeaveException`, final `balance_days = 0.00`.
- `testOppositeOrderMultiEmployeeBatchesCompleteWithoutDeadlock`: Forward (`[EMP-IT-A, EMP-IT-B]`) and reverse (`[EMP-IT-B, EMP-IT-A]`) concurrent batches both exited `0` without deadlock.
- `testPayrollRollbackLeavesZeroOrphansAndIdempotencyReplaysCleanly`: GL collision rolled back `payroll_runs`, `payroll_run_items`, and `UNPAID` leave deductions; duplicate `Idempotency-Key` replayed (`replayed === true`), balanced GL debits/credits matched, and mismatched payload threw `IdempotencyConflictException`.

---

## 5. Deployment & Migration Runbook

1. **Pre-Deployment Backup**:
   ```bash
   mysqldump --single-transaction --routines --triggers -u "$DB_USER" -p "$DB_NAME" > "backup_${DB_NAME}_$(date +%Y%m%d_%H%M%S).sql"
   ```
2. **Audit Legacy Data Before Cutover**:
   ```sql
   SELECT emp_code, lt.code, lb.balance_days
   FROM leave_balances lb
   JOIN employees e ON e.id = lb.employee_id
   JOIN leave_types lt ON lt.id = lb.leave_type_id
   WHERE lb.balance_days < 0;

   SELECT run_code, status, created_at
   FROM payroll_runs
   WHERE status = 'DRAFT';
   ```
3. **Deploy Application & Apply Additive Migration**:
   ```bash
   composer install --no-dev --optimize-autoloader
   cp .env.example .env   # Configure production DB_* credentials
   php scripts/init-db.php
   ```
   *(Applies `schema.sql` and `migrations/001_add_idempotency_keys.sql` idempotently.)*
4. **Post-Deploy Verification**:
   - Confirm `GET /health` returns `200 {"status":"ok","db":"connected"}`.
   - Run `composer test:unit` (and `composer test:integration` in staging).

---

## 6. Rollback & Operational Procedures

- **Application Rollback**: Re-point traffic to the `v1` artifact (`input 1.zip`). Because `migrations/001_add_idempotency_keys.sql` only adds `idempotency_keys` (`CREATE TABLE IF NOT EXISTS`), `v1` continues running without schema incompatibility.
- **Database Rollback (if restoring pre-release state)**:
  ```bash
  mysql -u "$DB_USER" -p "$DB_NAME" < backup_<timestamp>.sql
  ```
- **Stuck Idempotency Keys / Retries**: Failed transactions automatically roll back uncommitted `idempotency_keys` rows. Only completed responses (`status_code IS NOT NULL`) remain persisted; stale completed keys older than your retention window can be purged safely via `DELETE FROM idempotency_keys WHERE created_at < NOW() - INTERVAL 30 DAY`.
