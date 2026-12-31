-- Run once on a database created before reminders were sent before a
-- booking. Safe to re-run. Until it has run no reminder is sent.
USE malaeb_db;

-- When the reminder before the time went out (REMINDER_HOURS, 2 by default),
-- so it goes out once.
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS reminded_at TIMESTAMP NULL DEFAULT NULL AFTER hold_until;
