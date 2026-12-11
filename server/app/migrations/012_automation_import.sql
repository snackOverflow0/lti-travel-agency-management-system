-- 012 Phase 9: provenance for workflows rebuilt from Revision 27 automations (additive).
ALTER TABLE workflows ADD COLUMN origin VARCHAR(30) NULL, ADD COLUMN source_key VARCHAR(160) NULL, ADD UNIQUE KEY uq_workflows_source (source_key);
