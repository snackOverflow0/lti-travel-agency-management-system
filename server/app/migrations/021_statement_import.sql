-- 1.6.1: Viking statement import and automation email schedules. Additive only; safe to run twice.
ALTER TABLE contacts ADD COLUMN middle_name VARCHAR(100) NULL, ADD COLUMN title VARCHAR(20) NULL, ADD COLUMN gender VARCHAR(20) NULL, ADD COLUMN address_line VARCHAR(190) NULL, ADD COLUMN city VARCHAR(100) NULL, ADD COLUMN state VARCHAR(60) NULL, ADD COLUMN postal_code VARCHAR(20) NULL, ADD COLUMN country CHAR(2) NULL, ADD COLUMN emergency_json TEXT NULL;
ALTER TABLE bookings ADD COLUMN details_json MEDIUMTEXT NULL;
ALTER TABLE emails ADD COLUMN scheduled_at DATETIME NULL, ADD COLUMN plan_key VARCHAR(190) NULL;
ALTER TABLE emails ADD UNIQUE KEY uq_em_plan (plan_key);
CREATE TABLE IF NOT EXISTS statement_imports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  booking_number VARCHAR(40) NOT NULL,
  doc_types VARCHAR(60) NOT NULL,
  issue_date DATE NULL,
  trip_id INT UNSIGNED NULL,
  booking_id INT UNSIGNED NULL,
  folder VARCHAR(40) NULL,
  parsed_json MEDIUMTEXT NOT NULL,
  summary_json MEDIUMTEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_si_booking (booking_number),
  KEY idx_si_trip (trip_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
