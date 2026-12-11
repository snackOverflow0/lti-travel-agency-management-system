-- 014: library items and folders can belong to one person (NULL = shared with all staff, as before).
ALTER TABLE content_templates ADD COLUMN owner_user_id INT UNSIGNED NULL, ADD KEY idx_ct_owner (owner_user_id);
ALTER TABLE content_folders ADD COLUMN owner_user_id INT UNSIGNED NULL, ADD KEY idx_cf_owner (owner_user_id);
