# Query Optimization Benchmark — `dawn_billing_legacy`

> **Host:** `localhost:3306` · **Database:** `dawn_billing_legacy` · **Migration:** `billing_migration_optimized.sql`

---

## 1. Schema, Engine, Index, Quarantine & FK Verification

### 1.1 Changes Applied by `billing_migration_optimized.sql`
- **Storage Engine:** Converted `ledger_entries` from `MyISAM` to `InnoDB` (performed prior to transactional quarantine for `GTID_MODE=ON` consistency).
- **Data Hygiene / Quarantine:** Moved 3 anomalous rows (`4001`, `4002` orphan `invoice_id`s; `4003` tenant mismatch `3 != 5`) into `ledger_entries_quarantine` inside a `START TRANSACTION ... COMMIT` block.
- **Strict Constraints:** Converted `tenants.plan_tier`, `invoices.status`, and `ledger_entries.entry_type` from `VARCHAR` to `ENUM`; added `UNIQUE KEY uq_invoice_number` on `invoices(invoice_number)`.
- **Indexes Added:**
  - `tenants`: `idx_plan_tier`, `idx_created_at`
  - `invoices`: replaced `idx_tenant_only` with `idx_tenant_status_issued (tenant_id, status, issued_at)` and `idx_issued_at`
  - `ledger_entries`: replaced `idx_invoice_id` with `idx_invoice_entry_type (invoice_id, entry_type)`, `idx_tenant_recorded (tenant_id, recorded_at)`, and covering index `idx_recorded_tenant_entry (recorded_at, tenant_id, entry_type, amount_inr)`
- **Foreign Keys Enforced:** `fk_invoices_tenant`, `fk_ledger_invoice`, `fk_ledger_tenant` (`ON DELETE RESTRICT ON UPDATE CASCADE`).

### 1.2 Live Database Verification Output

**Tables & Engines:**
```text
+---------------------------+--------+------------+
| TABLE_NAME                | ENGINE | TABLE_ROWS |
+---------------------------+--------+------------+
| invoices                  | InnoDB |       2000 |
| ledger_entries            | InnoDB |       3980 |
| ledger_entries_quarantine | InnoDB |          3 |
| tenants                   | InnoDB |          5 |
+---------------------------+--------+------------+
```

**Row Counts:**
```text
+---------------------------+------+
| tbl                       | cnt  |
+---------------------------+------+
| tenants                   |    5 |
| invoices                  | 2000 |
| ledger_entries            | 4000 |
| ledger_entries_quarantine |    3 |
+---------------------------+------+
```

**Foreign Keys:**
```text
+----------------+--------------------+-----------------------+------------------------+
| TABLE_NAME     | CONSTRAINT_NAME    | REFERENCED_TABLE_NAME | REFERENCED_COLUMN_NAME |
+----------------+--------------------+-----------------------+------------------------+
| invoices       | fk_invoices_tenant | tenants               | id                     |
| ledger_entries | fk_ledger_invoice  | invoices              | id                     |
| ledger_entries | fk_ledger_tenant   | tenants               | id                     |
+----------------+--------------------+-----------------------+------------------------+
```

**Remaining Anomalies:**
```text
+-------------------+----------------------+
| remaining_orphans | remaining_mismatches |
+-------------------+----------------------+
|                 0 |                    0 |
+-------------------+----------------------+
```

---

## 2. Query 1 — Tenant Open/Overdue Invoice Rollup

- **Target SLA:** `< 150 ms`
- **Slow Query Log Baseline:** `1842.11 ms` (`1.842110 s`), `6005` rows examined
- **Live Pre-Optimization Baseline:** `0.847 ms` (`Index lookup on i using idx_tenant_only`, `400` rows scanned, `126` after filter, temporary table aggregate, `2` output rows)

### Live Post-Optimization `EXPLAIN`
```text
-> Sort: gross_billed_inr DESC
    -> Stream results  (cost=86.2 rows=44.7)
        -> Group aggregate: count(i.id), sum((i.amount_inr + i.tax_inr))  (cost=86.2 rows=44.7)
            -> Index range scan on i using idx_tenant_status_issued over (tenant_id = 1 AND status = 'PENDING' AND '2026-02-01 00:00:00' <= issued_at) OR (tenant_id = 1 AND status = 'OVERDUE' AND '2026-02-01 00:00:00' <= issued_at), with index condition: ((i.tenant_id = 1) and (i.`status` in ('OVERDUE','PENDING')) and (i.issued_at >= TIMESTAMP'2026-02-01 00:00:00'))  (cost=57.2 rows=126)

```

### Live Post-Optimization `EXPLAIN ANALYZE`
```text
-> Sort: gross_billed_inr DESC  (actual time=0.354..0.354 rows=2 loops=1)
    -> Stream results  (cost=86.2 rows=44.7) (actual time=0.287..0.343 rows=2 loops=1)
        -> Group aggregate: count(i.id), sum((i.amount_inr + i.tax_inr))  (cost=86.2 rows=44.7) (actual time=0.282..0.338 rows=2 loops=1)
            -> Index range scan on i using idx_tenant_status_issued over (tenant_id = 1 AND status = 'PENDING' AND '2026-02-01 00:00:00' <= issued_at) OR (tenant_id = 1 AND status = 'OVERDUE' AND '2026-02-01 00:00:00' <= issued_at), with index condition: ((i.tenant_id = 1) and (i.`status` in ('OVERDUE','PENDING')) and (i.issued_at >= TIMESTAMP'2026-02-01 00:00:00'))  (cost=57.2 rows=126) (actual time=0.0806..0.303 rows=126 loops=1)

```

| Metric | Slow Log Baseline | Live Pre-Opt | Live Post-Opt |
|---|---|---|---|
| **Execution Time** | 1,842.11 ms | 0.847 ms | **0.354 ms** |
| **Access Type** | Legacy unindexed | Index lookup (`idx_tenant_only`) | **Index range scan + ICP + Stream aggregate** |
| **Index Used** | None | `idx_tenant_only` | **`idx_tenant_status_issued`** |
| **Rows Scanned** | 6,005 | 400 | **126** |
| **Rows Filtered / Returned** | — / 2 | 126 / 2 | **126 / 2** |
| **SLA (< 150 ms)** | FAIL | PASS | **PASS** |

---

## 3. Query 2 — Ledger Entry Summary Over Date Range

- **Target SLA:** `< 200 ms`
- **Slow Query Log Baseline:** `2319.84 ms` (`2.319840 s`), `12009` rows examined (included unused `LEFT JOIN invoices`)
- **Live Pre-Optimization Baseline:** `10.6 ms` (`Table scan on le`, `4003` rows scanned, `1459` after filter, `10` output groups due to mismatch row `4003`)

### Live Post-Optimization `EXPLAIN`
```text
-> Sort: total_amount_inr DESC
    -> Table scan on <temporary>
        -> Aggregate using temporary table
            -> Filter: (le.recorded_at between '2026-01-15 00:00:00' and '2026-04-15 23:59:59')  (cost=293 rows=1456)
                -> Covering index range scan on le using idx_recorded_tenant_entry over ('2026-01-15 00:00:00' <= recorded_at <= '2026-04-15 23:59:59')  (cost=293 rows=1456)

```

### Live Post-Optimization `EXPLAIN ANALYZE`
```text
-> Sort: total_amount_inr DESC  (actual time=1.72..1.72 rows=9 loops=1)
    -> Table scan on <temporary>  (actual time=1.68..1.68 rows=9 loops=1)
        -> Aggregate using temporary table  (actual time=1.67..1.67 rows=9 loops=1)
            -> Filter: (le.recorded_at between '2026-01-15 00:00:00' and '2026-04-15 23:59:59')  (cost=293 rows=1456) (actual time=0.0728..0.821 rows=1456 loops=1)
                -> Covering index range scan on le using idx_recorded_tenant_entry over ('2026-01-15 00:00:00' <= recorded_at <= '2026-04-15 23:59:59')  (cost=293 rows=1456) (actual time=0.0695..0.442 rows=1456 loops=1)

```

| Metric | Slow Log Baseline | Live Pre-Opt | Live Post-Opt |
|---|---|---|---|
| **Execution Time** | 2,319.84 ms | 10.60 ms | **1.72 ms** |
| **Access Type** | Full scan + dead `LEFT JOIN` | Full table scan (`Table scan on le`) | **Covering index range scan** |
| **Index Used** | None | None | **`idx_recorded_tenant_entry`** |
| **Rows Scanned** | 12,009 | 4,003 | **1,456** (index-only) |
| **Rows Filtered / Returned** | — / — | 1,459 / 10 | **1,456 / 9** |
| **SLA (< 200 ms)** | FAIL | PASS | **PASS** |

---

## 4. SLA Summary

| Query | Target SLA | Slow Log | Pre-Opt (Live) | Post-Opt (Live) | Result |
|---|---|---|---|---|---|
| **Query 1** | `< 150 ms` | 1,842.11 ms | 0.847 ms | **0.354 ms** | **PASS** |
| **Query 2** | `< 200 ms` | 2,319.84 ms | 10.60 ms | **1.72 ms** | **PASS** |
