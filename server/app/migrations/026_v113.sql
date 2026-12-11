-- 1.11.3: public "Copy link" for itinerary templates. A link shows one itinerary only (no staff app). Additive; safe to run twice.
CREATE TABLE IF NOT EXISTS library_share_links (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  template_id INT UNSIGNED NOT NULL,
  token CHAR(32) NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  UNIQUE KEY uq_lsl_token (token),
  KEY idx_lsl_template (template_id, revoked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
