USE dawn_billing_legacy;

-- 1. Verify tables, engines, indexes, and foreign keys
SHOW TABLE STATUS FROM dawn_billing_legacy;

SELECT
    TABLE_NAME,
    CONSTRAINT_NAME,
    REFERENCED_TABLE_NAME,
    REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, CONSTRAINT_NAME;

-- 2. Profile Query 1: Tenant open/overdue invoice rollup
EXPLAIN
SELECT
    t.tenant_code,
    t.company_name,
    i.status,
    COUNT(i.id) AS invoice_count,
    SUM(i.amount_inr + i.tax_inr) AS gross_billed_inr
FROM invoices i
JOIN tenants t ON t.id = i.tenant_id
WHERE i.tenant_id = 1
  AND i.status IN ('OVERDUE', 'PENDING')
  AND i.issued_at >= '2026-02-01 00:00:00'
GROUP BY t.tenant_code, t.company_name, i.status
ORDER BY gross_billed_inr DESC;

EXPLAIN ANALYZE
SELECT
    t.tenant_code,
    t.company_name,
    i.status,
    COUNT(i.id) AS invoice_count,
    SUM(i.amount_inr + i.tax_inr) AS gross_billed_inr
FROM invoices i
JOIN tenants t ON t.id = i.tenant_id
WHERE i.tenant_id = 1
  AND i.status IN ('OVERDUE', 'PENDING')
  AND i.issued_at >= '2026-02-01 00:00:00'
GROUP BY t.tenant_code, t.company_name, i.status
ORDER BY gross_billed_inr DESC;

-- 3. Profile Query 2: Ledger entry summary over date range
EXPLAIN
SELECT
    le.tenant_id,
    le.entry_type,
    COUNT(*) AS entry_count,
    COALESCE(SUM(le.amount_inr), 0) AS total_amount_inr
FROM ledger_entries le
WHERE le.recorded_at BETWEEN '2026-01-15 00:00:00' AND '2026-04-15 23:59:59'
GROUP BY le.tenant_id, le.entry_type
ORDER BY total_amount_inr DESC;

EXPLAIN ANALYZE
SELECT
    le.tenant_id,
    le.entry_type,
    COUNT(*) AS entry_count,
    COALESCE(SUM(le.amount_inr), 0) AS total_amount_inr
FROM ledger_entries le
WHERE le.recorded_at BETWEEN '2026-01-15 00:00:00' AND '2026-04-15 23:59:59'
GROUP BY le.tenant_id, le.entry_type
ORDER BY total_amount_inr DESC;
