-- Run once on a database created before the refund policy. Safe to re-run.
-- Until it has run, cancelling works as before (nothing is refunded by the
-- site) and moving a booking has no limit; the log says so.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- How many times a booking was moved (one free move), and why and when it
-- was cancelled: by the customer, by the court, for weather or a fault, or
-- because it was never filled or paid in time.
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS moves_used    TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER series_id,
    ADD COLUMN IF NOT EXISTS cancelled_at  DATETIME NULL DEFAULT NULL AFTER moves_used,
    ADD COLUMN IF NOT EXISTS cancel_reason ENUM('customer','court','weather','fault','unfilled') NULL DEFAULT NULL AFTER cancelled_at;

-- Every refund the site makes, one row per refund. A payment can get more than
-- one (half on a late cancel, the other half if someone else books the time).
-- The unique key stops the same refund being made twice.
CREATE TABLE IF NOT EXISTS refunds (
    refund_id      INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT NOT NULL,
    payment_id     VARCHAR(64) NOT NULL,
    amount_halalas INT UNSIGNED NOT NULL,
    -- early: cancelled 24h+ ahead; late: cancelled later (half); rebooked: the
    -- other half, once someone else booked the time; court / weather / fault:
    -- the court called it off; no_place: paid, but the place had gone.
    reason         ENUM('early','late','rebooked','court','weather','fault','no_place') NOT NULL,
    booking_id     INT NOT NULL DEFAULT 0,
    share_id       INT NOT NULL DEFAULT 0,
    team_id        INT NOT NULL DEFAULT 0,
    status         ENUM('pending','done','failed') NOT NULL DEFAULT 'pending',
    gateway_ref    VARCHAR(64) NULL DEFAULT NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    done_at        TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_refund_once (payment_id, reason, booking_id, share_id, team_id),
    INDEX idx_refund_user (user_id),
    INDEX idx_refund_booking (booking_id),
    CONSTRAINT fk_refund_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- 10% off the next booking, given when the court cancels a customer's booking.
-- applied_*: the checkout it is being used on (taken when that payment goes
-- through; free again if that checkout is abandoned).
CREATE TABLE IF NOT EXISTS booking_credits (
    credit_id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id           INT NOT NULL,
    percent           TINYINT UNSIGNED NOT NULL,
    source_booking_id INT NOT NULL DEFAULT 0,
    applied_kind      ENUM('booking','series','share') NULL DEFAULT NULL,
    applied_id        INT NULL DEFAULT NULL,
    applied_halalas   INT UNSIGNED NOT NULL DEFAULT 0,
    used_at           TIMESTAMP NULL DEFAULT NULL,
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_credit_once (user_id, source_booking_id),
    INDEX idx_credit_user (user_id, used_at),
    CONSTRAINT fk_credit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);
