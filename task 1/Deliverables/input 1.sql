CREATE DATABASE IF NOT EXISTS dawn_billing_legacy;
USE dawn_billing_legacy;

-- Drop in reverse FK dependency order to avoid constraint violations
DROP TABLE IF EXISTS ledger_entries;
DROP TABLE IF EXISTS invoices;
DROP TABLE IF EXISTS tenants;

-- ─────────────────────────────────────────────────────────────────────────────
-- Tenants table
-- FIX #1: Added indexes on plan_tier and created_at (were intentionally absent,
--          causing full-table scans on every tier/date filter query).
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE tenants (
    id           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    tenant_code  VARCHAR(32)      NOT NULL,
    company_name VARCHAR(120)     NOT NULL,
    -- FIX #2: plan_tier changed from free-text VARCHAR to ENUM to enforce
    --          allowed values and prevent silent junk data.
    plan_tier    ENUM('starter', 'growth', 'enterprise') NOT NULL,
    billing_email VARCHAR(120)    NOT NULL,
    is_active    TINYINT(1)       NOT NULL DEFAULT 1,
    created_at   DATETIME         NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenant_code (tenant_code),
    -- FIX #1: indexes on commonly filtered columns
    KEY idx_plan_tier  (plan_tier),
    KEY idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─────────────────────────────────────────────────────────────────────────────
-- Invoices table
-- FIX #3: Added FOREIGN KEY on tenant_id to enforce referential integrity.
-- FIX #4: Added composite index (tenant_id, status, issued_at) for the most
--          common billing query pattern (was intentionally missing).
-- FIX #5: status changed to ENUM to prevent arbitrary status strings.
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE invoices (
    id             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    invoice_number VARCHAR(40)      NOT NULL,
    tenant_id      BIGINT UNSIGNED  NOT NULL,
    amount_inr     DECIMAL(12,2)    NOT NULL,
    tax_inr        DECIMAL(12,2)    NOT NULL DEFAULT 0.00,
    -- FIX #5: use ENUM instead of free-text VARCHAR
    status         ENUM('PAID', 'PENDING', 'OVERDUE', 'VOID') NOT NULL,
    issued_at      DATETIME         NOT NULL,
    paid_at        DATETIME         NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invoice_number (invoice_number),
    -- FIX #3: FK to tenants
    CONSTRAINT fk_invoices_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants (id)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    -- FIX #4: composite index replacing the single-column idx_tenant_only
    KEY idx_tenant_status_issued (tenant_id, status, issued_at),
    KEY idx_issued_at            (issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─────────────────────────────────────────────────────────────────────────────
-- Ledger entries table
-- FIX #6: Engine changed from MyISAM → InnoDB.
--          MyISAM has no FK support, no crash-safe transactions, and no
--          row-level locking — entirely wrong for financial ledger data.
-- FIX #7: Added FOREIGN KEY constraints on invoice_id and tenant_id.
-- FIX #8: Added composite indexes for common query patterns (were missing).
-- FIX #9: entry_type changed to ENUM.
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE ledger_entries (
    id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    invoice_id  BIGINT UNSIGNED  NOT NULL,
    tenant_id   BIGINT UNSIGNED  NOT NULL,
    -- FIX #9: enforce allowed entry types
    entry_type  ENUM('DEBIT', 'CREDIT', 'REFUND') NOT NULL,
    amount_inr  DECIMAL(12,2)    NOT NULL,
    note        VARCHAR(255)     NULL,
    recorded_at DATETIME         NOT NULL,
    PRIMARY KEY (id),
    -- FIX #7: FK constraints (requires InnoDB, hence FIX #6)
    CONSTRAINT fk_ledger_invoice
        FOREIGN KEY (invoice_id) REFERENCES invoices (id)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    CONSTRAINT fk_ledger_tenant
        FOREIGN KEY (tenant_id)  REFERENCES tenants (id)
        ON DELETE RESTRICT
        ON UPDATE CASCADE,
    -- FIX #8: replace single-column idx_invoice_id with better composite indexes
    KEY idx_invoice_entry_type (invoice_id, entry_type),
    KEY idx_tenant_recorded    (tenant_id, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;  -- FIX #6: was ENGINE=MyISAM
