-- 1.6: inbound email (IMAP) uses the existing emails/inbound columns, no new table needed.
-- Calendar sync (Google/Outlook) links each synced trip or task to the external calendar event it created, so it can update or remove that event later.
CREATE TABLE IF NOT EXISTS calendar_links (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  entity_type ENUM('trip','task') NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  external_event_id VARCHAR(300) NOT NULL,
  content_hash CHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cal_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
