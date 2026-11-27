-- ERP Payroll & Leave Balance Schema (MySQL 8.x)

CREATE TABLE IF NOT EXISTS employees (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  emp_code VARCHAR(32) NOT NULL UNIQUE,
  role_title VARCHAR(100) NOT NULL,
  department_code VARCHAR(16) NOT NULL,
  monthly_base_inr DECIMAL(12,2) NOT NULL,
  status ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_employees_dept (department_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_types (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(32) NOT NULL UNIQUE,
  name VARCHAR(64) NOT NULL,
  paid TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_balances (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  employee_id BIGINT NOT NULL,
  leave_type_id BIGINT NOT NULL,
  balance_days DECIMAL(6,2) NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_emp_leave_type (employee_id, leave_type_id),
  CONSTRAINT fk_leave_bal_emp FOREIGN KEY (employee_id) REFERENCES employees(id),
  CONSTRAINT fk_leave_bal_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leave_requests (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  request_code VARCHAR(64) NOT NULL UNIQUE,
  employee_id BIGINT NOT NULL,
  leave_type_id BIGINT NOT NULL,
  days_requested DECIMAL(6,2) NOT NULL,
  status ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_leave_req_emp FOREIGN KEY (employee_id) REFERENCES employees(id),
  CONSTRAINT fk_leave_req_type FOREIGN KEY (leave_type_id) REFERENCES leave_types(id),
  INDEX idx_leave_req_emp (employee_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_runs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  run_code VARCHAR(64) NOT NULL UNIQUE,
  period_month CHAR(7) NOT NULL,
  status ENUM('DRAFT', 'POSTED', 'FAILED', 'REVERSED') NOT NULL DEFAULT 'DRAFT',
  total_gross_inr DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  total_deduction_inr DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  total_net_inr DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_payroll_period (period_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_run_items (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  payroll_run_id BIGINT NOT NULL,
  employee_id BIGINT NOT NULL,
  gross_inr DECIMAL(12,2) NOT NULL,
  leave_deduction_inr DECIMAL(12,2) NOT NULL,
  net_pay_inr DECIMAL(12,2) NOT NULL,
  UNIQUE KEY uq_run_employee (payroll_run_id, employee_id),
  CONSTRAINT fk_pri_run FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs(id),
  CONSTRAINT fk_pri_emp FOREIGN KEY (employee_id) REFERENCES employees(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gl_journal_entries (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  journal_code VARCHAR(64) NOT NULL UNIQUE,
  reference_code VARCHAR(64) NOT NULL,
  description VARCHAR(200) NOT NULL,
  status ENUM('DRAFT', 'POSTED', 'VOID') NOT NULL DEFAULT 'DRAFT',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_gl_ref (reference_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gl_journal_lines (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  journal_entry_id BIGINT NOT NULL,
  account_code VARCHAR(32) NOT NULL,
  debit_inr DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  credit_inr DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  line_memo VARCHAR(120) NOT NULL,
  CONSTRAINT fk_gl_lines_entry FOREIGN KEY (journal_entry_id) REFERENCES gl_journal_entries(id),
  INDEX idx_gl_lines_account (account_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency_keys (
  idempotency_key VARCHAR(128) PRIMARY KEY,
  request_hash CHAR(64) NOT NULL,
  status_code INT NULL,
  response_json JSON NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Synthetic ERP Payroll & Leave Seed Data (zero PII)
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE idempotency_keys;
TRUNCATE TABLE gl_journal_lines;
TRUNCATE TABLE gl_journal_entries;
TRUNCATE TABLE payroll_run_items;
TRUNCATE TABLE payroll_runs;
TRUNCATE TABLE leave_requests;
TRUNCATE TABLE leave_balances;
TRUNCATE TABLE leave_types;
TRUNCATE TABLE employees;
SET FOREIGN_KEY_CHECKS = 1;

INSERT INTO leave_types (id, code, name, paid) VALUES
  (1, 'ANNUAL', 'Annual Paid Leave', 1),
  (2, 'SICK', 'Sick Leave', 1),
  (3, 'CASUAL', 'Casual Leave', 1),
  (4, 'UNPAID', 'Unpaid Leave Quota', 0);

INSERT INTO employees (id, emp_code, role_title, department_code, monthly_base_inr, status) VALUES
  (1, 'EMP-001', 'Software Engineer 01', 'ENG', 115500.00, 'ACTIVE'),
  (2, 'EMP-002', 'Operations Analyst 02', 'OPS', 99000.00, 'ACTIVE'),
  (3, 'EMP-003', 'Finance Associate 03', 'FIN', 77000.00, 'ACTIVE'),
  (4, 'EMP-004', 'HR Specialist 04', 'HR', 71500.00, 'ACTIVE'),
  (5, 'EMP-005', 'Software Engineer 05', 'ENG', 121000.00, 'ACTIVE'),
  (6, 'EMP-006', 'Operations Analyst 06', 'OPS', 88000.00, 'ACTIVE'),
  (7, 'EMP-007', 'Finance Associate 07', 'FIN', 82500.00, 'ACTIVE'),
  (8, 'EMP-008', 'HR Specialist 08', 'HR', 77000.00, 'ACTIVE'),
  (9, 'EMP-009', 'Software Engineer 09', 'ENG', 110000.00, 'ACTIVE'),
  (10, 'EMP-010', 'Operations Analyst 10', 'OPS', 93500.00, 'ACTIVE'),
  (11, 'EMP-011', 'Finance Associate 11', 'FIN', 88000.00, 'ACTIVE'),
  (12, 'EMP-012', 'HR Specialist 12', 'HR', 66000.00, 'ACTIVE'),
  (13, 'EMP-013', 'Software Engineer 13', 'ENG', 115500.00, 'ACTIVE'),
  (14, 'EMP-014', 'Operations Analyst 14', 'OPS', 99000.00, 'ACTIVE'),
  (15, 'EMP-015', 'Finance Associate 15', 'FIN', 77000.00, 'ACTIVE'),
  (16, 'EMP-016', 'HR Specialist 16', 'HR', 71500.00, 'ACTIVE'),
  (17, 'EMP-017', 'Software Engineer 17', 'ENG', 121000.00, 'ACTIVE'),
  (18, 'EMP-018', 'Operations Analyst 18', 'OPS', 88000.00, 'ACTIVE'),
  (19, 'EMP-019', 'Finance Associate 19', 'FIN', 82500.00, 'ACTIVE'),
  (20, 'EMP-020', 'HR Specialist 20', 'HR', 77000.00, 'ACTIVE');

INSERT INTO leave_balances (id, employee_id, leave_type_id, balance_days) VALUES
  (1, 1, 1, 11.00),
  (2, 1, 2, 6.00),
  (3, 1, 3, 5.00),
  (4, 1, 4, 10.00),
  (5, 2, 1, 12.00),
  (6, 2, 2, 6.00),
  (7, 2, 3, 5.00),
  (8, 2, 4, 10.00),
  (9, 3, 1, 13.00),
  (10, 3, 2, 6.00),
  (11, 3, 3, 5.00),
  (12, 3, 4, 10.00),
  (13, 4, 1, 14.00),
  (14, 4, 2, 6.00),
  (15, 4, 3, 5.00),
  (16, 4, 4, 10.00),
  (17, 5, 1, 10.00),
  (18, 5, 2, 6.00),
  (19, 5, 3, 5.00),
  (20, 5, 4, 10.00),
  (21, 6, 1, 11.00),
  (22, 6, 2, 6.00),
  (23, 6, 3, 5.00),
  (24, 6, 4, 10.00),
  (25, 7, 1, 12.00),
  (26, 7, 2, 6.00),
  (27, 7, 3, 5.00),
  (28, 7, 4, 10.00),
  (29, 8, 1, 13.00),
  (30, 8, 2, 6.00),
  (31, 8, 3, 5.00),
  (32, 8, 4, 10.00),
  (33, 9, 1, 14.00),
  (34, 9, 2, 6.00),
  (35, 9, 3, 5.00),
  (36, 9, 4, 10.00),
  (37, 10, 1, 10.00),
  (38, 10, 2, 6.00),
  (39, 10, 3, 5.00),
  (40, 10, 4, 10.00),
  (41, 11, 1, 11.00),
  (42, 11, 2, 6.00),
  (43, 11, 3, 5.00),
  (44, 11, 4, 10.00),
  (45, 12, 1, 12.00),
  (46, 12, 2, 6.00),
  (47, 12, 3, 5.00),
  (48, 12, 4, 10.00),
  (49, 13, 1, 13.00),
  (50, 13, 2, 6.00),
  (51, 13, 3, 5.00),
  (52, 13, 4, 10.00),
  (53, 14, 1, 14.00),
  (54, 14, 2, 6.00),
  (55, 14, 3, 5.00),
  (56, 14, 4, 10.00),
  (57, 15, 1, 10.00),
  (58, 15, 2, 6.00),
  (59, 15, 3, 5.00),
  (60, 15, 4, 10.00),
  (61, 16, 1, 11.00),
  (62, 16, 2, 6.00),
  (63, 16, 3, 5.00),
  (64, 16, 4, 10.00),
  (65, 17, 1, 12.00),
  (66, 17, 2, 6.00),
  (67, 17, 3, 5.00),
  (68, 17, 4, 10.00),
  (69, 18, 1, 1.00),
  (70, 18, 2, 2.00),
  (71, 18, 3, 1.50),
  (72, 18, 4, 10.00),
  (73, 19, 1, 2.00),
  (74, 19, 2, 2.00),
  (75, 19, 3, 1.50),
  (76, 19, 4, 10.00),
  (77, 20, 1, 3.00),
  (78, 20, 2, 2.00),
  (79, 20, 3, 1.50),
  (80, 20, 4, 2.00);

INSERT INTO leave_requests (id, request_code, employee_id, leave_type_id, days_requested, status) VALUES
  (1, 'LR-HIST-001', 1, 2, 1.00, 'APPROVED'),
  (2, 'LR-HIST-002', 2, 3, 1.00, 'APPROVED'),
  (3, 'LR-HIST-003', 3, 1, 1.00, 'APPROVED'),
  (4, 'LR-HIST-004', 4, 2, 1.00, 'PENDING'),
  (5, 'LR-HIST-005', 5, 3, 1.00, 'REJECTED'),
  (6, 'LR-HIST-006', 6, 1, 1.00, 'APPROVED'),
  (7, 'LR-HIST-007', 7, 2, 1.00, 'APPROVED'),
  (8, 'LR-HIST-008', 8, 3, 1.00, 'PENDING'),
  (9, 'LR-HIST-009', 9, 1, 1.00, 'APPROVED'),
  (10, 'LR-HIST-010', 10, 2, 1.00, 'REJECTED'),
  (11, 'LR-HIST-011', 11, 3, 1.00, 'APPROVED'),
  (12, 'LR-HIST-012', 12, 1, 1.00, 'PENDING'),
  (13, 'LR-HIST-013', 13, 2, 1.00, 'APPROVED'),
  (14, 'LR-HIST-014', 14, 3, 1.00, 'APPROVED'),
  (15, 'LR-HIST-015', 15, 1, 1.00, 'REJECTED');

INSERT INTO payroll_runs (id, run_code, period_month, status, total_gross_inr, total_deduction_inr, total_net_inr) VALUES
  (1, 'PR-2026-07', '2026-07', 'POSTED', 1820500.00, 12750.00, 1807750.00),
  (2, 'PR-2026-08', '2026-08', 'POSTED', 1820500.00, 12250.00, 1808250.00),
  (3, 'PR-2026-09', '2026-09', 'POSTED', 1820500.00, 11250.00, 1809250.00),
  (4, 'PR-2026-09-ERR', '2026-09', 'FAILED', 0.00, 0.00, 0.00);

INSERT INTO payroll_run_items (id, payroll_run_id, employee_id, gross_inr, leave_deduction_inr, net_pay_inr) VALUES
  (1, 1, 1, 115500.00, 0.00, 115500.00),
  (2, 1, 2, 99000.00, 0.00, 99000.00),
  (3, 1, 3, 77000.00, 0.00, 77000.00),
  (4, 1, 4, 71500.00, 0.00, 71500.00),
  (5, 1, 5, 121000.00, 0.00, 121000.00),
  (6, 1, 6, 88000.00, 4000.00, 84000.00),
  (7, 1, 7, 82500.00, 0.00, 82500.00),
  (8, 1, 8, 77000.00, 0.00, 77000.00),
  (9, 1, 9, 110000.00, 0.00, 110000.00),
  (10, 1, 10, 93500.00, 0.00, 93500.00),
  (11, 1, 11, 88000.00, 0.00, 88000.00),
  (12, 1, 12, 66000.00, 0.00, 66000.00),
  (13, 1, 13, 115500.00, 5250.00, 110250.00),
  (14, 1, 14, 99000.00, 0.00, 99000.00),
  (15, 1, 15, 77000.00, 0.00, 77000.00),
  (16, 1, 16, 71500.00, 0.00, 71500.00),
  (17, 1, 17, 121000.00, 0.00, 121000.00),
  (18, 1, 18, 88000.00, 0.00, 88000.00),
  (19, 1, 19, 82500.00, 0.00, 82500.00),
  (20, 1, 20, 77000.00, 3500.00, 73500.00),
  (21, 2, 1, 115500.00, 0.00, 115500.00),
  (22, 2, 2, 99000.00, 0.00, 99000.00),
  (23, 2, 3, 77000.00, 0.00, 77000.00),
  (24, 2, 4, 71500.00, 0.00, 71500.00),
  (25, 2, 5, 121000.00, 5500.00, 115500.00),
  (26, 2, 6, 88000.00, 0.00, 88000.00),
  (27, 2, 7, 82500.00, 0.00, 82500.00),
  (28, 2, 8, 77000.00, 0.00, 77000.00),
  (29, 2, 9, 110000.00, 0.00, 110000.00),
  (30, 2, 10, 93500.00, 0.00, 93500.00),
  (31, 2, 11, 88000.00, 0.00, 88000.00),
  (32, 2, 12, 66000.00, 3000.00, 63000.00),
  (33, 2, 13, 115500.00, 0.00, 115500.00),
  (34, 2, 14, 99000.00, 0.00, 99000.00),
  (35, 2, 15, 77000.00, 0.00, 77000.00),
  (36, 2, 16, 71500.00, 0.00, 71500.00),
  (37, 2, 17, 121000.00, 0.00, 121000.00),
  (38, 2, 18, 88000.00, 0.00, 88000.00),
  (39, 2, 19, 82500.00, 3750.00, 78750.00),
  (40, 2, 20, 77000.00, 0.00, 77000.00),
  (41, 3, 1, 115500.00, 0.00, 115500.00),
  (42, 3, 2, 99000.00, 0.00, 99000.00),
  (43, 3, 3, 77000.00, 0.00, 77000.00),
  (44, 3, 4, 71500.00, 3250.00, 68250.00),
  (45, 3, 5, 121000.00, 0.00, 121000.00),
  (46, 3, 6, 88000.00, 0.00, 88000.00),
  (47, 3, 7, 82500.00, 0.00, 82500.00),
  (48, 3, 8, 77000.00, 0.00, 77000.00),
  (49, 3, 9, 110000.00, 0.00, 110000.00),
  (50, 3, 10, 93500.00, 0.00, 93500.00),
  (51, 3, 11, 88000.00, 4000.00, 84000.00),
  (52, 3, 12, 66000.00, 0.00, 66000.00),
  (53, 3, 13, 115500.00, 0.00, 115500.00),
  (54, 3, 14, 99000.00, 0.00, 99000.00),
  (55, 3, 15, 77000.00, 0.00, 77000.00),
  (56, 3, 16, 71500.00, 0.00, 71500.00),
  (57, 3, 17, 121000.00, 0.00, 121000.00),
  (58, 3, 18, 88000.00, 4000.00, 84000.00),
  (59, 3, 19, 82500.00, 0.00, 82500.00),
  (60, 3, 20, 77000.00, 0.00, 77000.00);

INSERT INTO gl_journal_entries (id, journal_code, reference_code, description, status) VALUES
  (1, 'GL-PR-2026-07', 'PR-2026-07', 'Payroll run 2026-07', 'POSTED'),
  (2, 'GL-PR-2026-08', 'PR-2026-08', 'Payroll run 2026-08', 'POSTED'),
  (3, 'GL-PR-2026-09', 'PR-2026-09', 'Payroll run 2026-09', 'POSTED');

INSERT INTO gl_journal_lines (id, journal_entry_id, account_code, debit_inr, credit_inr, line_memo) VALUES
  (1, 1, 'EXP-5100', 1820500.00, 0.00, 'Gross salaries 2026-07'),
  (2, 1, 'LIAB-2100', 0.00, 1807750.00, 'Net payroll payable 2026-07'),
  (3, 1, 'LIAB-2200', 0.00, 12750.00, 'Unpaid leave recovery 2026-07'),
  (4, 2, 'EXP-5100', 1820500.00, 0.00, 'Gross salaries 2026-08'),
  (5, 2, 'LIAB-2100', 0.00, 1808250.00, 'Net payroll payable 2026-08'),
  (6, 2, 'LIAB-2200', 0.00, 12250.00, 'Unpaid leave recovery 2026-08'),
  (7, 3, 'EXP-5100', 1820500.00, 0.00, 'Gross salaries 2026-09'),
  (8, 3, 'LIAB-2100', 0.00, 1809250.00, 'Net payroll payable 2026-09'),
  (9, 3, 'LIAB-2200', 0.00, 11250.00, 'Unpaid leave recovery 2026-09');
