-- 016: team sharing. Trips and contacts are shared with the whole team by default (agency_managed=1);
-- contacts get collaborators; notes on trips and contacts; library items and folders get an agency access level and per-person shares.
ALTER TABLE trips ADD COLUMN agency_managed TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE contacts ADD COLUMN agency_managed TINYINT(1) NOT NULL DEFAULT 1;
CREATE TABLE IF NOT EXISTS contact_collaborators (contact_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, added_at DATETIME NOT NULL, PRIMARY KEY (contact_id, user_id), KEY idx_cc_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS record_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, entity_type VARCHAR(20) NOT NULL, entity_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, deleted_at DATETIME NULL, KEY idx_notes_entity (entity_type, entity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS library_shares (item_type VARCHAR(10) NOT NULL, item_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, can_edit TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (item_type, item_id, user_id), KEY idx_ls_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE content_templates ADD COLUMN agency_access VARCHAR(8) NOT NULL DEFAULT 'edit';
ALTER TABLE content_folders ADD COLUMN agency_access VARCHAR(8) NOT NULL DEFAULT 'edit';
UPDATE content_templates SET agency_access='none' WHERE owner_user_id IS NOT NULL;
UPDATE content_folders SET agency_access='none' WHERE owner_user_id IS NOT NULL;
INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('team_sharing_default', '1', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_key=setting_key;
-- Collaborator: works on shared trips and contacts (view and edit), tasks, documents, calls and email; no money pages, no creating contacts.
INSERT INTO roles (code, name, is_staff) SELECT 'collaborator', 'Collaborator', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE code='collaborator');
INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN ('trips.view','trips.edit','contacts.view','contacts.edit','documents.view','documents.manage','tasks.manage','library.view','calls.use','email.send','bookings.manage') WHERE r.code='collaborator';
