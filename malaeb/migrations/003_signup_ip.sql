-- Run once on a database created before sign-ups were rate-limited.
-- Safe to re-run. Until it has run, register.php skips the limit (and logs it).
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS and run this file once.
USE malaeb_db;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS created_ip VARCHAR(45) NULL DEFAULT NULL AFTER phone_verified_at,
    ADD INDEX IF NOT EXISTS idx_created_ip (created_ip, created_at);
