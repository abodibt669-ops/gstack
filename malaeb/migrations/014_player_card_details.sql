-- Run once on a database created before the fuller player card (photo,
-- preferred foot or hand, a line about yourself). Safe to re-run. Needs 008.
-- Until it has run, the card works as before without those; the log says so.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- All optional, and each one the player chooses to show to other players or
-- not (show_*). Strangers see these cards, so the photo starts hidden; the
-- strong side and the line about yourself start shown. No age is kept.
ALTER TABLE player_profiles
    ADD COLUMN IF NOT EXISTS photo          CHAR(36) NULL DEFAULT NULL AFTER open_to_invites,
    ADD COLUMN IF NOT EXISTS preferred_side ENUM('right','left','both') NULL DEFAULT NULL AFTER photo,
    ADD COLUMN IF NOT EXISTS bio            VARCHAR(160) NULL DEFAULT NULL AFTER preferred_side,
    ADD COLUMN IF NOT EXISTS show_photo     TINYINT(1) NOT NULL DEFAULT 0 AFTER bio,
    ADD COLUMN IF NOT EXISTS show_side      TINYINT(1) NOT NULL DEFAULT 1 AFTER show_photo,
    ADD COLUMN IF NOT EXISTS show_bio       TINYINT(1) NOT NULL DEFAULT 1 AFTER show_side;
