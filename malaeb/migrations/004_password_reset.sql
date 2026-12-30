-- Run once on a database created before the forgotten-password flow.
-- Safe to re-run. Until it has run, phone codes (sign-up and reset) stay off,
-- sessions are not ended after a password change, and the log says so.
--
-- A code that was waiting when this runs stops working (codes now carry
-- their purpose, and it is part of what is checked); the customer just asks
-- for a new one. Codes only live 10 minutes anyway.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS and run this file once.
USE malaeb_db;

-- Goes up whenever the password changes; older sessions are then ended.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS session_epoch INT UNSIGNED NOT NULL DEFAULT 0 AFTER created_ip;

ALTER TABLE phone_codes
    ADD COLUMN IF NOT EXISTS purpose ENUM('signup','reset') NOT NULL DEFAULT 'signup' AFTER user_id,
    DROP INDEX IF EXISTS idx_user,
    ADD INDEX IF NOT EXISTS idx_user_purpose (user_id, purpose, code_id);
