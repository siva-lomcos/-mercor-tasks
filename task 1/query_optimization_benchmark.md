# Query Optimization Benchmark — `dawn_billing_legacy`

> **Run date:** 2026-11-26 · **MySQL:** 26.7.0 (Homebrew / arm64)
> **Source file:** `benchmark_queries.sql`

---

## 1. Schema & FK Verification

### 1.1 Table Status

| Table | Engine | Rows (est.) | Data length | Index length | Collation |
|-------|--------|-------------|-------------|--------------|-----------|
| `tenants` | **InnoDB** | 5 | 16,384 B | 49,152 B | utf8mb4_0900_ai_ci |
| `invoices` | **InnoDB** | 2,000 | 196,608 B | 262,144 B | utf8mb4_0900_ai_ci |
| `ledger_entries` | **InnoDB** | 4,000 | 16,384 B | 32,768 B | utf8mb4_0900_ai_ci |
| `ledger_entries_quarantine` | InnoDB | 0 | 16,384 B | 16,384 B | utf8mb4_0900_ai_ci |

All three main tables confirm InnoDB — the MyISAM fix applied successfully.

### 1.2 Foreign Key Constraints

| Child table | Constraint | References | Column |
|-------------|-----------|------------|--------|
| `invoices` | `fk_invoices_tenant` | `tenants` | `id` |
| `ledger_entries` | `fk_ledger_invoice` | `invoices` | `id` |
| `ledger_entries` | `fk_ledger_tenant` | `tenants` | `id` |

All 3 FK constraints are active and enforced.

### 1.3 Row Counts (Actual)

| Table | Rows |
|-------|------|
| `tenants` | 5 |
| `invoices` | 2,000 |
| `ledger_entries` | 4,000 |

---

## 2. Query 1 — Tenant Open/Overdue Invoice Rollup

```sql
SELECT
    t.tenant_code,
    t.company_name,
    i.status,
    COUNT(i.id)                    AS invoice_count,
    SUM(i.amount_inr + i.tax_inr) AS gross_billed_inr
FROM invoices i
JOIN tenants t ON t.id = i.tenant_id
WHERE i.tenant_id = 1
  AND i.status IN ('OVERDUE', 'PENDING')
  AND i.issued_at >= '2026-02-01 00:00:00'
GROUP BY t.tenant_code, t.company_name, i.status
ORDER BY gross_billed_inr DESC;
```

**Slow query log baseline:** `Query_time: 1.842 s` · `Rows_examined: 6,005` · SLA target: < 150 ms

---

### 2.1 EXPLAIN (Query 1)

```
-> Sort: gross_billed_inr DESC
    -> Stream results  (cost=86.2 rows=44.7)
        -> Group aggregate: count(i.id), sum((i.amount_inr + i.tax_inr))  (cost=86.2 rows=44.7)
            -> Index range scan on i using idx_tenant_status_issued
               over (tenant_id = 1 AND status = 'PENDING'  AND '2026-02-01 00:00:00' <= issued_at)
                 OR (tenant_id = 1 AND status = 'OVERDUE' AND '2026-02-01 00:00:00' <= issued_at)
               with index condition: (
                   (i.tenant_id = 1) AND
                   (i.status IN ('OVERDUE','PENDING')) AND
                   (i.issued_at >= TIMESTAMP'2026-02-01 00:00:00')
               )  (cost=57.2 rows=126)
```

| Attribute | Value |
|-----------|-------|
| Access type | **Index range scan** (`idx_tenant_status_issued`) |
| Index condition pushdown | Yes — all 3 predicates pushed to storage engine |
| Estimated rows scanned | **126** |
| Estimated cost | 86.2 |
| Rows returned | 2 groups |

---

### 2.2 EXPLAIN ANALYZE (Query 1)

```
-> Sort: gross_billed_inr DESC
   (actual time=0.333..0.333 rows=2 loops=1)

    -> Stream results  (cost=86.2 rows=44.7)
       (actual time=0.266..0.323 rows=2 loops=1)

        -> Group aggregate: count(i.id), sum((i.amount_inr + i.tax_inr))  (cost=86.2 rows=44.7)
           (actual time=0.263..0.319 rows=2 loops=1)

            -> Index range scan on i using idx_tenant_status_issued
               over (tenant_id=1 AND status='PENDING'  AND issued_at >= ...)
                 OR (tenant_id=1 AND status='OVERDUE' AND issued_at >= ...)
               (cost=57.2 rows=126) (actual time=0.0879..0.285 rows=126 loops=1)
```

#### Actual Timings

| Node | Actual time (start..end) | Actual rows | Loops |
|------|--------------------------|-------------|-------|
| Index range scan (`idx_tenant_status_issued`) | 0.088 ms..0.285 ms | 126 | 1 |
| Group aggregate | 0.263 ms..0.319 ms | 2 | 1 |
| Stream results | 0.266 ms..0.323 ms | 2 | 1 |
| **Sort (total wall time)** | **0.333 ms..0.333 ms** | **2** | **1** |

**Total execution time: ~0.333 ms** — a ~5,530x improvement over the slow-query-log baseline of 1,842 ms.
The composite index `idx_tenant_status_issued (tenant_id, status, issued_at)` enables a targeted range scan examining only 126 rows instead of the former 6,005. **SLA MET** (target: < 150 ms).

#### Estimation Accuracy (Q1)

| Metric | Estimated | Actual |
|--------|-----------|--------|
| Rows from index scan | 126 | 126 |
| Output groups | 44.7 | 2 |

The optimizer overestimates output groups (44.7 vs actual 2) because statistics on ENUM cardinality are coarse at this row count. This does not affect the access path chosen.

---

## 3. Query 2 — Ledger Entry Summary Over Date Range

```sql
SELECT
    le.tenant_id,
    le.entry_type,
    COUNT(*)                          AS entry_count,
    COALESCE(SUM(le.amount_inr), 0)   AS total_amount_inr
FROM ledger_entries le
WHERE le.recorded_at BETWEEN '2026-01-15 00:00:00' AND '2026-04-15 23:59:59'
GROUP BY le.tenant_id, le.entry_type
ORDER BY total_amount_inr DESC;
```

**Slow query log baseline:** `Query_time: 2.320 s` · `Rows_examined: 12,009` · SLA target: < 200 ms

---

### 3.1 EXPLAIN (Query 2)

```
-> Sort: total_amount_inr DESC
    -> Table scan on <temporary>
        -> Aggregate using temporary table
            -> Filter: (le.recorded_at BETWEEN '2026-01-15 00:00:00'
                                            AND '2026-04-15 23:59:59')  (cost=403 rows=442)
                -> Table scan on le  (cost=403 rows=3980)
```

| Attribute | Value |
|-----------|-------|
| Access type | **Full table scan** on `ledger_entries` |
| Index used | None — `recorded_at` not covered by any usable index |
| Estimated rows scanned | **3,980** (full table) |
| Estimated cost | 403 |
| Estimated matching rows | 442 |

**WARNING:** Query 2 performs a full table scan — MySQL reads all 4,000 ledger rows, applies the date filter post-scan, then aggregates into a temp table. As the table grows this scales linearly and the SLA will not hold.

---

### 3.2 EXPLAIN ANALYZE (Query 2)

```
-> Sort: total_amount_inr DESC
   (actual time=3.38..3.39 rows=9 loops=1)

    -> Table scan on <temporary>
       (actual time=3.36..3.36 rows=9 loops=1)

        -> Aggregate using temporary table
           (actual time=3.36..3.36 rows=9 loops=1)

            -> Filter: (le.recorded_at BETWEEN '2026-01-15 00:00:00'
                                            AND '2026-04-15 23:59:59')
               (cost=403 rows=442) (actual time=0.253..2.37 rows=1,456 loops=1)

                -> Table scan on le
                   (cost=403 rows=3980) (actual time=0.109..1.30 rows=4,000 loops=1)
```

#### Actual Timings

| Node | Actual time (start..end) | Actual rows | Loops |
|------|--------------------------|-------------|-------|
| Full table scan on `le` | 0.109 ms..1.30 ms | 4,000 | 1 |
| Filter (`recorded_at BETWEEN`) | 0.253 ms..2.37 ms | 1,456 | 1 |
| Aggregate (temp table) | —..3.36 ms | 9 | 1 |
| Table scan on `<temporary>` | —..3.36 ms | 9 | 1 |
| **Sort (total wall time)** | **3.38 ms..3.39 ms** | **9** | **1** |

**Total execution time: ~3.39 ms** at 4,000 rows. Within SLA today, but this is a linear scan — at 100k rows this becomes ~85 ms; at 1M rows it exceeds the 200 ms SLA.

#### Estimation Accuracy (Q2)

| Metric | Estimated | Actual |
|--------|-----------|--------|
| Rows scanned (full table) | 3,980 | 4,000 |
| Rows passing date filter | 442 | 1,456 |
| Output groups | — | 9 |

The optimizer severely underestimated rows passing the date filter (442 est. vs 1,456 actual — 3.3x off). Without an index on `recorded_at`, histogram statistics are sparse, causing the planner to consistently mis-cost this query.

---

## 4. Comparison Summary

| | Query 1 | Query 2 |
|---|---------|---------|
| **SLA target** | < 150 ms | < 200 ms |
| **Slow log baseline** | 1,842 ms | 2,320 ms |
| **Actual (post-fix)** | **0.333 ms** PASS | **3.39 ms** PASS |
| **Improvement** | ~5,530x | ~684x |
| **Access type** | Index range scan | Full table scan (WARNING) |
| **Rows examined** | 126 / 2,000 | 4,000 / 4,000 |
| **Index used** | `idx_tenant_status_issued` | None |
| **Scales safely?** | Yes | No — linear scan |

---

## 5. Remaining Optimization Recommendation

Query 2 still uses a full table scan. Add a covering index on `recorded_at` to enable a range scan:

```sql
-- Option A: simple range index
ALTER TABLE ledger_entries
  ADD KEY idx_recorded_at (recorded_at);

-- Option B: covering composite (avoids table lookup entirely for this query)
ALTER TABLE ledger_entries
  ADD KEY idx_recorded_tenant_entry (recorded_at, tenant_id, entry_type, amount_inr);
```

With Option B, the optimizer can satisfy the entire query from the index alone (index-only scan), eliminating the temp-table aggregate step and making the query scale to millions of rows within SLA.
