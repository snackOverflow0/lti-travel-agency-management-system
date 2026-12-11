-- 013 Phase 9: staff-only sign-in by default (client portal sign-in off until the owner allows it); built-in scheduler clock.
INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('portal_login_enabled','0',UTC_TIMESTAMP()), ('webcron_last','0',UTC_TIMESTAMP());
ALTER TABLE workflows ADD COLUMN activated_at DATETIME NULL;
