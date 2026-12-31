-- Run once on a database created before the fixed weekly booking. Safe to
-- re-run. Until it has run, the booking page books one date, as before.
--
-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS from those lines and run this file once.
USE malaeb_db;

-- A booking made once for the same time every week (الحجز الثابت). Each week
-- is an ordinary row in bookings, pointing back here; the series is paid in
-- one go, and each week can be cancelled on its own or the rest stopped.
CREATE TABLE IF NOT EXISTS booking_series (
    series_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    court_id    INT NOT NULL,
    start_time  TIME NOT NULL,
    end_time    TIME NOT NULL,
    first_date  DATE NOT NULL,
    weeks       TINYINT UNSIGNED NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    status      ENUM('pending','confirmed','stopped','cancelled') NOT NULL DEFAULT 'pending',
    invoice_ref VARCHAR(64) NULL,
    payment_id  VARCHAR(64) NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_series_user (user_id),
    CONSTRAINT fk_series_user  FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE CASCADE,
    CONSTRAINT fk_series_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_series_weeks CHECK (weeks BETWEEN 2 AND 52)
);

ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS series_id INT NULL DEFAULT NULL AFTER hold_until,
    ADD INDEX IF NOT EXISTS idx_series (series_id);
