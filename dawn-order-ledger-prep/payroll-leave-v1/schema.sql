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
