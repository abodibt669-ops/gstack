-- Run once on a database created before player cards, ratings and points.
-- Safe to re-run. Until it has run, there are no cards, no ratings and no
-- points, and group shares are paid in full, as before.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- A player's card: where they play from, and whether teams may invite them.
CREATE TABLE IF NOT EXISTS player_profiles (
    user_id         INT PRIMARY KEY,
    -- One of the districts in config/districts.php, used for "nearby".
    district        VARCHAR(60) NULL DEFAULT NULL,
    open_to_invites TINYINT(1) NOT NULL DEFAULT 1,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- What they play: one row per sport, with their position and level.
CREATE TABLE IF NOT EXISTS player_sports (
    user_id  INT NOT NULL,
    sport    ENUM('Football','Padel','Basketball','Volleyball','Tennis') NOT NULL,
    position VARCHAR(20) NOT NULL,
    level    ENUM('beginner','intermediate','advanced') NOT NULL,
    PRIMARY KEY (user_id, sport),
    INDEX idx_sport_position (sport, position),
    CONSTRAINT fk_psport_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- After a match, the players in it rate each other, 1 to 5 stars, once each.
CREATE TABLE IF NOT EXISTS player_ratings (
    rating_id  INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    rater_id   INT NOT NULL,
    rated_id   INT NOT NULL,
    stars      TINYINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rating (booking_id, rater_id, rated_id),
    INDEX idx_rated (rated_id),
    CONSTRAINT fk_rating_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_rater FOREIGN KEY (rater_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_rated FOREIGN KEY (rated_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_rating_stars CHECK (stars BETWEEN 1 AND 5),
    CONSTRAINT chk_rating_self CHECK (rater_id <> rated_id)
);

-- Each player's points, as a ledger: + for a match played, - when points pay
-- part of their own share. booking_id / share_id are 0 when they don't apply,
-- so the unique key stops the same match (or share) counting twice.
CREATE TABLE IF NOT EXISTS player_points (
    entry_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    points     INT NOT NULL,
    reason     ENUM('match','discount') NOT NULL,
    booking_id INT NOT NULL DEFAULT 0,
    share_id   INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_points_once (user_id, reason, booking_id, share_id),
    INDEX idx_points_user (user_id),
    CONSTRAINT fk_points_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A share can be paid partly with the player's points: how many points, what
-- they took off, and who pays for that (config/features.php).
ALTER TABLE group_shares
    ADD COLUMN IF NOT EXISTS points_used      INT UNSIGNED NOT NULL DEFAULT 0 AFTER amount_halalas,
    ADD COLUMN IF NOT EXISTS discount_halalas INT UNSIGNED NOT NULL DEFAULT 0 AFTER points_used,
    ADD COLUMN IF NOT EXISTS discount_paid_by ENUM('wagti','owner') NULL DEFAULT NULL AFTER discount_halalas;
