-- 1.11.14: emails can be deleted from the Emails tab (kept in the database with a deleted date, hidden everywhere in LTI).
-- Also clears the saved "last test email" result that held a personal test address. Additive; safe to run twice.
ALTER TABLE emails ADD COLUMN deleted_at DATETIME NULL, ADD COLUMN deleted_by INT UNSIGNED NULL;
ALTER TABLE emails ADD KEY idx_emails_deleted (deleted_at);
DELETE FROM app_settings WHERE setting_key='mail_last_test' AND setting_value LIKE '%castelochristopher00%';
