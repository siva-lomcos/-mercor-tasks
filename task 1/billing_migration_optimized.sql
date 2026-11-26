-- ============================================================
-- billing_migration_optimized.sql
-- Database: dawn_billing_legacy
-- Purpose : Idempotent optimization migration — applies engine
--           fix, ENUM constraints, composite/covering indexes,
--           FK constraints, and quarantines data anomalies.
-- Run     : mysql -u root -p dawn_billing_legacy < billing_migration_optimized.sql
-- ============================================================

USE dawn_billing_legacy;

-- ────────────────────────────────────────────────────────────
-- STEP 1: Convert ledger_entries engine MyISAM → InnoDB
--   Must happen BEFORE the transactional quarantine step when
--   GTID_MODE=ON, because MySQL forbids modifying MyISAM and
--   InnoDB tables inside the same transaction (ERROR 1785).
--   Safe to run before FKs are added; idempotent if already InnoDB.
-- ────────────────────────────────────────────────────────────

ALTER TABLE ledger_entries ENGINE = InnoDB;

-- ────────────────────────────────────────────────────────────
-- STEP 2: Quarantine anomalous ledger rows (in a transaction)
--   • Orphaned rows  : invoice_id references a non-existent invoice
--   • Mismatch rows  : ledger.tenant_id ≠ invoices.tenant_id
-- Uses an intermediate table so the operation is atomic and
-- auditable before FK enforcement is added.
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS ledger_entries_quarantine (
    id          BIGINT UNSIGNED NOT NULL,
    invoice_id  BIGINT UNSIGNED NOT NULL,
    tenant_id   BIGINT UNSIGNED NOT NULL,
    entry_type  VARCHAR(20)     NOT NULL,
    amount_inr  DECIMAL(12,2)   NOT NULL,
    note        VARCHAR(255)    NULL,
    recorded_at DATETIME        NOT NULL,
    quarantine_reason VARCHAR(120) NOT NULL,
    quarantined_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;

-- 2a. Orphaned rows (invoice_id not present in invoices)
INSERT INTO ledger_entries_quarantine
    (id, invoice_id, tenant_id, entry_type, amount_inr, note, recorded_at, quarantine_reason)
SELECT le.id, le.invoice_id, le.tenant_id, le.entry_type,
       le.amount_inr, le.note, le.recorded_at,
       'ORPHAN: invoice_id has no matching invoices.id'
FROM ledger_entries le
WHERE NOT EXISTS (SELECT 1 FROM invoices i WHERE i.id = le.invoice_id)
  AND NOT EXISTS (SELECT 1 FROM ledger_entries_quarantine q WHERE q.id = le.id);

-- 2b. Tenant-mismatch rows (ledger.tenant_id ≠ invoice.tenant_id)
INSERT INTO ledger_entries_quarantine
    (id, invoice_id, tenant_id, entry_type, amount_inr, note, recorded_at, quarantine_reason)
SELECT le.id, le.invoice_id, le.tenant_id, le.entry_type,
       le.amount_inr, le.note, le.recorded_at,
       CONCAT('MISMATCH: ledger.tenant_id=', le.tenant_id,
              ' but invoice.tenant_id=', i.tenant_id)
FROM ledger_entries le
JOIN invoices i ON i.id = le.invoice_id
WHERE le.tenant_id <> i.tenant_id
  AND NOT EXISTS (SELECT 1 FROM ledger_entries_quarantine q WHERE q.id = le.id);

-- 2c. Remove quarantined rows from the live table
DELETE le FROM ledger_entries le
WHERE EXISTS (SELECT 1 FROM ledger_entries_quarantine q WHERE q.id = le.id);

COMMIT;

-- ────────────────────────────────────────────────────────────
-- STEP 3: Apply ENUM constraints (idempotent via MODIFY COLUMN)
--   Converts free-text VARCHAR columns to strict ENUM types
--   to prevent invalid value insertion at the storage layer.
-- ────────────────────────────────────────────────────────────

-- 3a. tenants.plan_tier
ALTER TABLE tenants
    MODIFY COLUMN plan_tier ENUM('starter','growth','enterprise') NOT NULL;

-- 3b. invoices.status
ALTER TABLE invoices
    MODIFY COLUMN status ENUM('PAID','PENDING','OVERDUE','VOID') NOT NULL;

-- 3c. ledger_entries.entry_type
ALTER TABLE ledger_entries
    MODIFY COLUMN entry_type ENUM('DEBIT','CREDIT','REFUND') NOT NULL;

-- ────────────────────────────────────────────────────────────
-- STEP 4: Add UNIQUE key on invoices.invoice_number (idempotent)
-- ────────────────────────────────────────────────────────────

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'invoices'
      AND INDEX_NAME   = 'uq_invoice_number'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE invoices ADD UNIQUE KEY uq_invoice_number (invoice_number)',
    'SELECT ''uq_invoice_number already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ────────────────────────────────────────────────────────────
-- STEP 5: Drop the weak single-column index on invoices and
--         add composite + covering indexes (idempotent checks)
-- ────────────────────────────────────────────────────────────

-- 5a. Drop old weak index idx_tenant_only (if present)
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'invoices'
      AND INDEX_NAME   = 'idx_tenant_only'
);
SET @sql := IF(@idx > 0,
    'ALTER TABLE invoices DROP KEY idx_tenant_only',
    'SELECT ''idx_tenant_only not present'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5b. Add composite index (tenant_id, status, issued_at) on invoices
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'invoices'
      AND INDEX_NAME   = 'idx_tenant_status_issued'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE invoices ADD KEY idx_tenant_status_issued (tenant_id, status, issued_at)',
    'SELECT ''idx_tenant_status_issued already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5c. Add issued_at index on invoices
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'invoices'
      AND INDEX_NAME   = 'idx_issued_at'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE invoices ADD KEY idx_issued_at (issued_at)',
    'SELECT ''idx_issued_at already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5d. Add plan_tier and created_at indexes on tenants
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'tenants'
      AND INDEX_NAME   = 'idx_plan_tier'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE tenants ADD KEY idx_plan_tier (plan_tier)',
    'SELECT ''idx_plan_tier already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'tenants'
      AND INDEX_NAME   = 'idx_created_at'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE tenants ADD KEY idx_created_at (created_at)',
    'SELECT ''idx_created_at already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5e. Drop old weak idx_invoice_id on ledger_entries, add composites
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'ledger_entries'
      AND INDEX_NAME   = 'idx_invoice_id'
);
SET @sql := IF(@idx > 0,
    'ALTER TABLE ledger_entries DROP KEY idx_invoice_id',
    'SELECT ''idx_invoice_id not present'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'ledger_entries'
      AND INDEX_NAME   = 'idx_invoice_entry_type'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE ledger_entries ADD KEY idx_invoice_entry_type (invoice_id, entry_type)',
    'SELECT ''idx_invoice_entry_type already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'ledger_entries'
      AND INDEX_NAME   = 'idx_tenant_recorded'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE ledger_entries ADD KEY idx_tenant_recorded (tenant_id, recorded_at)',
    'SELECT ''idx_tenant_recorded already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5f. Covering index on ledger_entries for Query 2 (recorded_at range + group by)
SET @idx := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME   = 'ledger_entries'
      AND INDEX_NAME   = 'idx_recorded_tenant_entry'
);
SET @sql := IF(@idx = 0,
    'ALTER TABLE ledger_entries ADD KEY idx_recorded_tenant_entry (recorded_at, tenant_id, entry_type, amount_inr)',
    'SELECT ''idx_recorded_tenant_entry already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ────────────────────────────────────────────────────────────
-- STEP 6: Add FK constraints (idempotent)
-- ────────────────────────────────────────────────────────────

-- 6a. fk_invoices_tenant
SET @fk := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME        = 'invoices'
      AND CONSTRAINT_NAME   = 'fk_invoices_tenant'
      AND CONSTRAINT_TYPE   = 'FOREIGN KEY'
);
SET @sql := IF(@fk = 0,
    'ALTER TABLE invoices ADD CONSTRAINT fk_invoices_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT ON UPDATE CASCADE',
    'SELECT ''fk_invoices_tenant already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6b. fk_ledger_invoice
SET @fk := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME        = 'ledger_entries'
      AND CONSTRAINT_NAME   = 'fk_ledger_invoice'
      AND CONSTRAINT_TYPE   = 'FOREIGN KEY'
);
SET @sql := IF(@fk = 0,
    'ALTER TABLE ledger_entries ADD CONSTRAINT fk_ledger_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE RESTRICT ON UPDATE CASCADE',
    'SELECT ''fk_ledger_invoice already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6c. fk_ledger_tenant
SET @fk := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = 'dawn_billing_legacy'
      AND TABLE_NAME        = 'ledger_entries'
      AND CONSTRAINT_NAME   = 'fk_ledger_tenant'
      AND CONSTRAINT_TYPE   = 'FOREIGN KEY'
);
SET @sql := IF(@fk = 0,
    'ALTER TABLE ledger_entries ADD CONSTRAINT fk_ledger_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE RESTRICT ON UPDATE CASCADE',
    'SELECT ''fk_ledger_tenant already exists'' AS info'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ────────────────────────────────────────────────────────────
-- STEP 7: ANALYZE TABLE to refresh optimizer statistics
-- ────────────────────────────────────────────────────────────

ANALYZE TABLE tenants;
ANALYZE TABLE invoices;
ANALYZE TABLE ledger_entries;

-- ────────────────────────────────────────────────────────────
-- STEP 8: Verification report
-- ────────────────────────────────────────────────────────────

-- 8a. Final row counts
SELECT 'tenants'               AS tbl, COUNT(*) AS cnt FROM tenants
UNION ALL SELECT 'invoices',            COUNT(*) FROM invoices
UNION ALL SELECT 'ledger_entries',      COUNT(*) FROM ledger_entries
UNION ALL SELECT 'ledger_entries_quarantine', COUNT(*) FROM ledger_entries_quarantine;

-- 8b. Engine verification
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
ORDER BY TABLE_NAME;

-- 8c. FK verification
SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = 'dawn_billing_legacy'
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, CONSTRAINT_NAME;

-- 8d. Zero anomalies check
SELECT
    (SELECT COUNT(*) FROM ledger_entries le
     WHERE NOT EXISTS (SELECT 1 FROM invoices i WHERE i.id = le.invoice_id))
        AS remaining_orphans,
    (SELECT COUNT(*) FROM ledger_entries le
     JOIN invoices i ON i.id = le.invoice_id
     WHERE le.tenant_id <> i.tenant_id)
        AS remaining_mismatches;

-- 8e. Quarantine contents
SELECT id, invoice_id, tenant_id, amount_inr, quarantine_reason, quarantined_at
FROM ledger_entries_quarantine
ORDER BY id;
