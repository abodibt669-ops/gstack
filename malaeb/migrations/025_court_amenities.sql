-- Run once on a database created before courts said whether they are covered
-- or air-conditioned. Safe to re-run. Until it has run, the court forms have
-- no such boxes and the cards show nothing about it.
USE malaeb_db;

ALTER TABLE courts
    ADD COLUMN IF NOT EXISTS is_covered TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN IF NOT EXISTS has_ac     TINYINT(1) NOT NULL DEFAULT 0 AFTER is_covered;
