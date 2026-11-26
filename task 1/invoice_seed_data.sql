USE dawn_billing_legacy;

SET @OLD_FK_CHECKS = @@FOREIGN_KEY_CHECKS;
SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE ledger_entries;
TRUNCATE TABLE invoices;
TRUNCATE TABLE tenants;

-- Restore FK checks BEFORE inserts so constraint violations are caught
-- (original code restored them here too — placement is correct)
SET FOREIGN_KEY_CHECKS = @OLD_FK_CHECKS;

-- ─────────────────────────────────────────────────────────────────────────────
-- 1. Seed tenants
-- ─────────────────────────────────────────────────────────────────────────────
INSERT INTO tenants (id, tenant_code, company_name, plan_tier, billing_email, is_active, created_at) VALUES
(1, 'TNT-1001', 'BluePeak Logistics Pvt Ltd',  'enterprise', 'billing@bluepeak-example.in',  1, '2025-01-10 09:00:00'),
(2, 'TNT-1002', 'NorthWind Retail Systems',     'growth',     'accounts@northwind-example.in', 1, '2025-02-14 11:30:00'),
(3, 'TNT-1003', 'HarborLine Cloud Ops',         'starter',    'finance@harborline-example.in', 1, '2025-03-01 08:15:00'),
(4, 'TNT-1004', 'Kaveri MedTech Solutions',     'enterprise', 'ap@kaverimed-example.in',       0, '2025-01-22 14:45:00'),
(5, 'TNT-1005', 'Deccan FinServe Labs',         'growth',     'payables@deccanfin-example.in', 1, '2025-04-05 10:20:00');

-- ─────────────────────────────────────────────────────────────────────────────
-- 2. Generate 2,000 synthetic invoices (n = 1 … 2000)
-- ─────────────────────────────────────────────────────────────────────────────
INSERT INTO invoices (id, invoice_number, tenant_id, amount_inr, tax_inr, status, issued_at, paid_at)
SELECT
    seq.n AS id,
    CONCAT('INV-2026-', LPAD(seq.n, 6, '0')) AS invoice_number,
    ((seq.n - 1) % 5) + 1 AS tenant_id,
    ROUND(1500 + ((seq.n * 37) % 45000) + (((seq.n * 13) % 100) / 100), 2) AS amount_inr,
    ROUND((1500 + ((seq.n * 37) % 45000)) * 0.18, 2) AS tax_inr,
    CASE
        WHEN seq.n % 7  = 0 THEN 'OVERDUE'
        WHEN seq.n % 4  = 0 THEN 'PENDING'
        WHEN seq.n % 19 = 0 THEN 'VOID'
        ELSE 'PAID'
    END AS status,
    DATE_ADD('2026-01-01 00:00:00', INTERVAL (seq.n * 3) HOUR) AS issued_at,
    CASE
        WHEN seq.n % 7 = 0 OR seq.n % 4 = 0 OR seq.n % 19 = 0 THEN NULL
        ELSE DATE_ADD('2026-01-01 02:00:00', INTERVAL (seq.n * 3) HOUR)
    END AS paid_at
FROM (
    SELECT
        (thousands.d * 1000) + (hundreds.d * 100) + (tens.d * 10) + ones.d + 1 AS n
    FROM
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ones
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) tens
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) hundreds
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1) thousands
    -- 4-level cross-join: ones×tens×hundreds×(0,1) → n = 1..2000
    -- (thousands capped at d=1 so max n = 1*1000 + 9*100 + 9*10 + 9 + 1 = 2000)
) seq
WHERE seq.n <= 2000
ORDER BY seq.n;

-- ─────────────────────────────────────────────────────────────────────────────
-- 3. Generate 4,000 synthetic ledger entries (n = 1 … 4000)
-- ─────────────────────────────────────────────────────────────────────────────
INSERT INTO ledger_entries (id, invoice_id, tenant_id, entry_type, amount_inr, note, recorded_at)
SELECT
    lseq.n AS id,
    ((lseq.n - 1) % 2000) + 1 AS invoice_id,
    (((lseq.n - 1) % 2000) % 5) + 1 AS tenant_id,
    CASE
        WHEN lseq.n % 5  = 0 THEN 'CREDIT'
        WHEN lseq.n % 11 = 0 THEN 'REFUND'
        ELSE 'DEBIT'
    END AS entry_type,
    ROUND(500 + ((lseq.n * 29) % 20000) + (((lseq.n * 7) % 100) / 100), 2) AS amount_inr,
    CONCAT('Batch entry #', lseq.n) AS note,
    DATE_ADD('2026-01-01 00:05:00', INTERVAL (lseq.n * 90) MINUTE) AS recorded_at
FROM (
    SELECT
        (thousands.d * 1000) + (hundreds.d * 100) + (tens.d * 10) + ones.d + 1 AS n
    FROM
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) ones
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) tens
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) hundreds
    CROSS JOIN
        (SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
         UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) thousands
) lseq
WHERE lseq.n <= 4000
ORDER BY lseq.n;

-- ─────────────────────────────────────────────────────────────────────────────
-- FIX #B: Removed the three intentionally-broken "poison" ledger rows:
--
--   Row 4001: invoice_id=99901 → does not exist (only 2000 invoices seeded).
--             Would violate FK fk_ledger_invoice and corrupt ledger integrity.
--
--   Row 4002: invoice_id=99902 → same problem as above.
--
--   Row 4003: invoice_id=10, tenant_id=3 → Invoice #10 belongs to tenant_id=5
--             ((10-1)%5)+1 = 5), not 3. Tenant mismatch corrupts the ledger.
--
-- FIX #C: Removed the deprecated VALUES() syntax inside ON DUPLICATE KEY UPDATE.
--         MySQL 8.0.20+ deprecated VALUES(col); the correct modern syntax uses
--         a row alias:
--
--   INSERT INTO t (...) VALUES (...) AS new_row
--   ON DUPLICATE KEY UPDATE col = new_row.col, ...;
--
--         Since the corrected rows are removed entirely, no ODKU clause is needed.
-- ─────────────────────────────────────────────────────────────────────────────

-- Verification counts
SELECT 'tenants'       AS tbl, COUNT(*) AS cnt FROM tenants
UNION ALL
SELECT 'invoices',              COUNT(*)        FROM invoices
UNION ALL
SELECT 'ledger_entries',        COUNT(*)        FROM ledger_entries;
