# payroll-leave-v1

Legacy PHP 8 + PDO MySQL (`pdo_mysql`) ERP payroll and leave-balance module (`v1` brownfield baseline).

## Quick Start

1. Copy `.env.example` to `.env` and start MySQL (or point `.env` to an existing MySQL instance).
2. Install PHP dependencies and load schema + seed:
   ```bash
   composer install
   php scripts/init-db.php "../input 2.sql"
   ```
3. Run baseline unit tests:
   ```bash
   composer lint
   composer test
   ```
4. Reproduce concurrency & rollback flaws:
   ```bash
   php scripts/reproduce-flaws.php
   ```
5. Start the HTTP server:
   ```bash
   php -S 127.0.0.1:8080 -t public
   ```

## Endpoints

- `GET /health`
- `GET /api/employees`
- `GET /api/leave/balances`
- `GET /api/leave/balances/{empCode}`
- `POST /api/leave/deduct`
- `GET /api/payroll/runs`
- `GET /api/payroll/runs/{runCode}`
- `POST /api/payroll/post`
- `GET /api/gl/journals/{journalCode}`
