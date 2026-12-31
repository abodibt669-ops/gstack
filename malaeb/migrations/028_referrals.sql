-- Run once on a database created before "invite a friend". Safe to re-run.
-- Until it has run there is no invite page and no referral credit.
USE malaeb_db;

-- Each user's invite code (made the first time they open the invite page),
-- who invited them, and when the invite earned its credit.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS ref_code CHAR(8) NULL AFTER session_epoch,
    ADD COLUMN IF NOT EXISTS referred_by INT NULL AFTER ref_code,
    ADD COLUMN IF NOT EXISTS referral_done_at TIMESTAMP NULL DEFAULT NULL AFTER referred_by,
    ADD UNIQUE INDEX IF NOT EXISTS uq_ref_code (ref_code);

-- A credit is a percentage off the next booking (the court cancelled, 011),
-- or now a fixed amount (a friend's first game): amount_halalas, usable for
-- REFERRAL_CREDIT_DAYS. paid_by says who carries it.
ALTER TABLE booking_credits
    ADD COLUMN IF NOT EXISTS kind ENUM('court', 'referral') NOT NULL DEFAULT 'court' AFTER user_id,
    ADD COLUMN IF NOT EXISTS amount_halalas INT UNSIGNED NOT NULL DEFAULT 0 AFTER percent,
    ADD COLUMN IF NOT EXISTS paid_by ENUM('wagti', 'owner') NULL AFTER amount_halalas;
