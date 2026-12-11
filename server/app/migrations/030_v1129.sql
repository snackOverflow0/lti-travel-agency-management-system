-- 1.11.29: advisor phone numbers on the staff profiles (used in client emails: "call me at ...").
-- Matches by name; a person whose name doesn't match exactly is left unchanged (set it in Staff > profile).
UPDATE users SET phone='352-922-5038 ext. 100' WHERE is_active=1 AND (full_name='Andy Bailey' OR full_name='Andy') AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-519-0124 ext. 103' WHERE is_active=1 AND full_name LIKE 'Anisa%' AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-703-2569 ext. 106' WHERE is_active=1 AND full_name LIKE 'Caroline%' AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-340-0103 ext. 108' WHERE is_active=1 AND full_name LIKE 'Debbie%' AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-877-3467 ext. 109' WHERE is_active=1 AND (full_name='Hannah V' OR email='hannahv@luxurytravelinstitute.com') AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-418-0260 ext. 101' WHERE is_active=1 AND full_name IN ('Hannah C','Hannah') AND email<>'hannahv@luxurytravelinstitute.com' AND (phone IS NULL OR phone='');
UPDATE users SET phone='352-515-9151 ext. 110' WHERE is_active=1 AND (full_name='Chloe Sy' OR email='chloe@luxurytravelinstitute.com') AND (phone IS NULL OR phone='');
INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('phones_1129', '1', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value='1', updated_at=UTC_TIMESTAMP();
