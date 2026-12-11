-- 1.11.17: a client payment can belong to a booking (the automatic $50 initial payment recorded when a Viking statement is imported),
-- and the contact lead status gains Active / Inactive. The old lead status values stay until the owner approves the conversion.
-- Additive; safe to run twice.
ALTER TABLE payments ADD COLUMN booking_id INT UNSIGNED NULL;
ALTER TABLE payments ADD KEY idx_pay_booking (booking_id);
ALTER TABLE contacts MODIFY lead_status ENUM('new','contacted','qualified','quoted','won','lost','active','inactive') NULL;
