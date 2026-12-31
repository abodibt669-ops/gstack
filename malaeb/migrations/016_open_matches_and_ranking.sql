-- Run once on a database created before open matches and the district
-- ranking. Safe to re-run. Needs 005 (group booking), 008 (player cards) and
-- 015 (skill ratings). Until it has run, neither shows; the log says so.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- An open match is a group booking whose organiser let players at their
-- level take the open places (open_matches.php). open_level is the
-- organiser's level (1-99) when they opened it; NULL means not open.
ALTER TABLE booking_groups
    ADD COLUMN IF NOT EXISTS open_level TINYINT UNSIGNED NULL DEFAULT NULL AFTER unpaid_policy,
    ADD COLUMN IF NOT EXISTS opened_at  TIMESTAMP NULL DEFAULT NULL AFTER open_level;

-- Appear in your district's ranking (ranking.php) only if you say yes.
ALTER TABLE player_profiles
    ADD COLUMN IF NOT EXISTS show_in_ranking TINYINT(1) NOT NULL DEFAULT 0 AFTER show_bio;
