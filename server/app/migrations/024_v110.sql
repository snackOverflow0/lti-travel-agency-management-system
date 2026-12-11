-- 1.10.0: referrals, email attachments. Additive only; safe to run twice.
ALTER TABLE contacts ADD COLUMN referred_by_contact_id INT UNSIGNED NULL, ADD COLUMN referral_reward_cents INT UNSIGNED NULL, ADD COLUMN referral_status VARCHAR(20) NULL, ADD COLUMN referral_paid_at DATETIME NULL;
ALTER TABLE contacts ADD KEY idx_contacts_referred_by (referred_by_contact_id);
CREATE TABLE IF NOT EXISTS email_attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email_id INT UNSIGNED NOT NULL, document_id INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL,
  UNIQUE KEY uq_email_doc (email_id, document_id), KEY idx_ea_doc (document_id),
  CONSTRAINT fk_ea_email FOREIGN KEY (email_id) REFERENCES emails(id) ON DELETE CASCADE,
  CONSTRAINT fk_ea_doc FOREIGN KEY (document_id) REFERENCES documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
