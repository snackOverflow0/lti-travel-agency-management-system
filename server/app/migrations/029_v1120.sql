-- 1.11.20: invoices like Tern's Back office › Accounting › Invoices and Commission invoices.
-- An invoice can bill a client, a supplier or an agent; a commission invoice bills a supplier for a booking's commission.
-- A payment on a commission invoice is recorded as commission received on that booking. Additive; safe to run twice.
ALTER TABLE invoices ADD COLUMN kind ENUM('standard','commission') NOT NULL DEFAULT 'standard';
ALTER TABLE invoices ADD COLUMN recipient_type ENUM('client','supplier','agent') NOT NULL DEFAULT 'client';
ALTER TABLE invoices ADD COLUMN supplier_id INT UNSIGNED NULL;
ALTER TABLE invoices ADD COLUMN agent_user_id INT UNSIGNED NULL;
ALTER TABLE invoices ADD COLUMN bill_to_name VARCHAR(190) NULL;
ALTER TABLE invoices ADD COLUMN bill_to_email VARCHAR(190) NULL;
ALTER TABLE invoices ADD KEY idx_inv_kind (kind, status);
ALTER TABLE payments ADD COLUMN commission_line_id INT UNSIGNED NULL
