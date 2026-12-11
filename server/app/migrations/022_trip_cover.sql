-- 1.7.0: trip cover photo (a library photo's document). Additive only; safe to run twice.
ALTER TABLE trips ADD COLUMN cover_document_id INT UNSIGNED NULL;
