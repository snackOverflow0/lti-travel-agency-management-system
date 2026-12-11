-- 015: remember where imported records came from, so re-running an import never duplicates them.
ALTER TABLE contacts ADD COLUMN source_key VARCHAR(160) NULL, ADD UNIQUE KEY uq_contacts_source (source_key);
ALTER TABLE suppliers ADD COLUMN source_key VARCHAR(160) NULL, ADD UNIQUE KEY uq_suppliers_source (source_key);
ALTER TABLE trips ADD COLUMN source_key VARCHAR(160) NULL, ADD UNIQUE KEY uq_trips_source (source_key);
ALTER TABLE bookings ADD COLUMN source_key VARCHAR(160) NULL, ADD UNIQUE KEY uq_bookings_source (source_key);
