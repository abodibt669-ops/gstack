-- Run once on a database created before group booking and the waiting list.
-- Safe to re-run. Until it has run, both features stay off (the booking page
-- books for one, as before, and offers no waiting list) and the log says so.
--
-- It adds to malaeb_db, the database the site already uses; nothing existing is
-- changed except one new, empty column on bookings.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from that line and run this file once.
USE malaeb_db;

-- How long an unpaid (pending) booking keeps its slot beyond the usual
-- PENDING_HOLD_MINUTES. Only group bookings set it: once the organiser has
-- paid their share, the slot is held while the friends pay theirs.
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS hold_until DATETIME NULL DEFAULT NULL AFTER payment_id;

-- A booking shared by several players, each paying their own part.
CREATE TABLE IF NOT EXISTS booking_groups (
    group_id      INT AUTO_INCREMENT PRIMARY KEY,
    booking_id    INT NOT NULL,
    -- The secret in the link the organiser sends to friends (group.php?t=...).
    token         CHAR(32) NOT NULL,
    players       TINYINT UNSIGNED NOT NULL,
    -- Shares in halalas. The organiser's takes any rounding left over, so the
    -- shares always add up to exactly the booking's price.
    first_halalas INT UNSIGNED NOT NULL,
    share_halalas INT UNSIGNED NOT NULL,
    -- Friends can pay until this time (Riyadh time, like the bookings).
    pay_by        DATETIME NOT NULL,
    -- What happens if not everyone has paid by then (config/groups.php), kept
    -- as it was when the group was made, so changing the setting later never
    -- changes the rules for groups already under way.
    unpaid_policy ENUM('organizer','cancel') NOT NULL,
    -- When the organiser was told the deadline had passed (once).
    reminded_at   TIMESTAMP NULL DEFAULT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_group_booking (booking_id),
    UNIQUE KEY uq_group_token (token),
    CONSTRAINT fk_group_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT chk_group_players CHECK (players BETWEEN 2 AND 50)
);

-- One payment towards a group: a player's own share, or the organiser paying
-- for several places at once (covers > 1).
CREATE TABLE IF NOT EXISTS group_shares (
    share_id       INT AUTO_INCREMENT PRIMARY KEY,
    group_id       INT NOT NULL,
    user_id        INT NOT NULL,
    covers         TINYINT UNSIGNED NOT NULL DEFAULT 1,
    amount_halalas INT UNSIGNED NOT NULL,
    status         ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
    -- Same pair as on bookings: the invoice made for this share, and the
    -- payment that settled it.
    invoice_ref    VARCHAR(64) NULL,
    payment_id     VARCHAR(64) NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at        TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_share_group (group_id, status),
    INDEX idx_share_user (user_id, status),
    CONSTRAINT fk_share_group FOREIGN KEY (group_id) REFERENCES booking_groups(group_id) ON DELETE CASCADE,
    CONSTRAINT fk_share_user  FOREIGN KEY (user_id)  REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_share_covers CHECK (covers >= 1)
);

-- Customers waiting for a time that is already booked. When it frees up they
-- get a text and a note on the site (includes/waitlist.php).
CREATE TABLE IF NOT EXISTS waitlist (
    wait_id      INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    court_id     INT NOT NULL,
    booking_date DATE NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    -- waiting: slot taken; notified: told it is free; removed: left the list
    -- (or booked it).
    status       ENUM('waiting','notified','removed') NOT NULL DEFAULT 'waiting',
    notified_at  TIMESTAMP NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wait (user_id, court_id, booking_date, start_time, end_time),
    INDEX idx_wait_slot (court_id, booking_date, status),
    INDEX idx_wait_user (user_id, status),
    CONSTRAINT fk_wait_user  FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE CASCADE,
    CONSTRAINT fk_wait_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_wait_times CHECK (end_time > start_time)
);
