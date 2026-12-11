-- 1.11.0: staff referrers, accounting like Tern (commission statements, unclaimed, payouts, payout statements), booking change history. Additive only; safe to run twice.
ALTER TABLE contacts ADD COLUMN referred_by_user_id INT UNSIGNED NULL;
CREATE TABLE IF NOT EXISTS commission_statements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, kind ENUM('single','multiple','host') NOT NULL DEFAULT 'single',
  supplier_id INT UNSIGNED NULL, sender VARCHAR(190) NULL, method ENUM('ach','wire','check','mobile','credit_card','cash','other') NULL, received_on DATE NULL,
  total_amount DECIMAL(14,2) NOT NULL DEFAULT 0, currency CHAR(3) NOT NULL DEFAULT 'USD', status ENUM('open','closed','approved') NOT NULL DEFAULT 'open',
  notes VARCHAR(500) NULL, document_id INT UNSIGNED NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  KEY idx_cs_received (received_on), KEY idx_cs_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS commission_statement_lines (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, statement_id INT UNSIGNED NOT NULL, confirmation_number VARCHAR(60) NULL, client_name VARCHAR(190) NULL,
  booking_name VARCHAR(190) NULL, start_date DATE NULL, amount DECIMAL(14,2) NOT NULL DEFAULT 0, booking_id INT UNSIGNED NULL, suggested_booking_id INT UNSIGNED NULL,
  status ENUM('unmatched','matched','claimed') NOT NULL DEFAULT 'unmatched', receipt_id INT UNSIGNED NULL, claimed_by INT UNSIGNED NULL, claimed_at DATETIME NULL, created_at DATETIME NOT NULL,
  KEY idx_csl_statement (statement_id), KEY idx_csl_status (status), KEY idx_csl_conf (confirmation_number),
  CONSTRAINT fk_csl_statement FOREIGN KEY (statement_id) REFERENCES commission_statements(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS payout_adjustments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL,
  kind ENUM('bonus','commission','credit','fee','group','override','recall','tax','tc_credit','coop','other') NOT NULL DEFAULT 'other',
  amount DECIMAL(14,2) NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'USD', payable_to INT UNSIGNED NOT NULL, ready_on DATE NULL, paid_on DATE NULL, note VARCHAR(500) NULL,
  status ENUM('ready','on_hold','paid') NOT NULL DEFAULT 'ready', payout_statement_id INT UNSIGNED NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL,
  KEY idx_pa_user (payable_to, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS payout_statements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(190) NOT NULL, payable_to INT UNSIGNED NOT NULL, paid_on DATE NOT NULL, total DECIMAL(14,2) NOT NULL DEFAULT 0,
  currency CHAR(3) NOT NULL DEFAULT 'USD', lines_json MEDIUMTEXT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL,
  KEY idx_ps_user (payable_to, paid_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS booking_changes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, booking_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, field VARCHAR(60) NOT NULL,
  old_value VARCHAR(500) NULL, new_value VARCHAR(500) NULL, created_at DATETIME NOT NULL,
  KEY idx_bc_booking (booking_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
