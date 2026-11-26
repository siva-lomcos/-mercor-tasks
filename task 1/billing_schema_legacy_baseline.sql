-- ============================================================
-- LEGACY BASELINE SCHEMA (pre-optimization) — for benchmarking
-- Original defects intentionally preserved for before/after comparison
-- ============================================================
CREATE DATABASE IF NOT EXISTS dawn_billing_legacy;
USE dawn_billing_legacy;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS ledger_entries;
DROP TABLE IF EXISTS ledger_entries_quarantine;
DROP TABLE IF EXISTS invoices;
DROP TABLE IF EXISTS tenants;
SET FOREIGN_KEY_CHECKS = 1;

-- Tenants: missing indexes on plan_tier and created_at
CREATE TABLE tenants (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_code   VARCHAR(32)     NOT NULL,
    company_name  VARCHAR(120)    NOT NULL,
    plan_tier     VARCHAR(24)     NOT NULL,
    billing_email VARCHAR(120)    NOT NULL,
    is_active     TINYINT(1)      NOT NULL DEFAULT 1,
    created_at    DATETIME        NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenant_code (tenant_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Invoices: missing composite index, no FK, free-text status
CREATE TABLE invoices (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invoice_number VARCHAR(40)     NOT NULL,
    tenant_id      BIGINT UNSIGNED NOT NULL,
    amount_inr     DECIMAL(12,2)   NOT NULL,
    tax_inr        DECIMAL(12,2)   NOT NULL DEFAULT 0.00,
    status         VARCHAR(24)     NOT NULL,
    issued_at      DATETIME        NOT NULL,
    paid_at        DATETIME        NULL,
    PRIMARY KEY (id),
    KEY idx_tenant_only (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ledger entries: MyISAM, no FKs, missing indexes, free-text entry_type
CREATE TABLE ledger_entries (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    invoice_id  BIGINT UNSIGNED NOT NULL,
    tenant_id   BIGINT UNSIGNED NOT NULL,
    entry_type  VARCHAR(20)     NOT NULL,
    amount_inr  DECIMAL(12,2)   NOT NULL,
    note        VARCHAR(255)    NULL,
    recorded_at DATETIME        NOT NULL,
    PRIMARY KEY (id),
    KEY idx_invoice_id (invoice_id)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4;
