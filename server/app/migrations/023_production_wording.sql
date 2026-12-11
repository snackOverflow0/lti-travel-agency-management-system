-- 1.8.0: replace leftover "prototype" wording in imported library items and draft workflow descriptions. Safe to run more than once.
UPDATE content_templates SET summary='Name only (imported from Tern)' WHERE summary='Name only in the prototype library';
UPDATE workflows SET description=REPLACE(description, 'Rebuilt from the Revision 27 prototype. ', 'Imported from Tern. ') WHERE description LIKE '%Revision 27 prototype%';
INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('wording_180', '1', UTC_TIMESTAMP());
-- Tick off "Review and send" tasks whose automation email was already queued or sent.
UPDATE tasks t JOIN emails e ON t.dedupe_key = LEFT(CONCAT(e.plan_key, ':review'), 190) SET t.status='completed', t.completed_at=UTC_TIMESTAMP(), t.updated_at=UTC_TIMESTAMP(), t.version=t.version+1 WHERE e.plan_key IS NOT NULL AND e.status IN ('queued','sending','accepted') AND t.status NOT IN ('completed','archived');
