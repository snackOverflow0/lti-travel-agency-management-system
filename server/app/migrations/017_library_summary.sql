-- 017 (release 1.3.1): cached light summary of each library template body, so library lists never read full bodies.
-- Safe to run twice: "Apply database updates" skips a column that already exists. Filled automatically on the next listing.
ALTER TABLE content_templates ADD COLUMN body_summary TEXT NULL;
