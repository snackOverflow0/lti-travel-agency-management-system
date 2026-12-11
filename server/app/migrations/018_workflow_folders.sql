-- 018 (release 1.4.0): automation/workflow folders, as in the Tern library (EXPEDITIONS, OCEANS, RIVERS ...).
-- Safe to run twice. Existing names like "OCEANS: Final payment reminder" are moved into folder OCEANS automatically on the next list.
ALTER TABLE workflows ADD COLUMN folder VARCHAR(80) NULL, ADD KEY idx_wf_folder (folder, status);
