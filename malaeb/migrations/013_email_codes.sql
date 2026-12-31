-- Run once on a database created before codes by email. Safe to re-run.
-- Until it has run, WAGTI_CODE_CHANNEL=email leaves the code step off (sign-up
-- and login work as before the code step) and the log says so; the SMS
-- channel is not affected.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- When a code sent by email was typed back: proves the email address, and
-- only that. phone_verified_at stays as it was (an email code says nothing
-- about the phone number).
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS email_verified_at TIMESTAMP NULL DEFAULT NULL AFTER phone_verified_at;

-- How each code went out, and the address an email code went to.
ALTER TABLE phone_codes
    ADD COLUMN IF NOT EXISTS channel ENUM('sms','email') NOT NULL DEFAULT 'sms' AFTER purpose,
    ADD COLUMN IF NOT EXISTS email VARCHAR(100) NULL DEFAULT NULL AFTER phone;
