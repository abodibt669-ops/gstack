-- Run once on a database created before extras with a booking. Safe to re-run.
-- Until it has run, the booking page offers no extras and the owner has no
-- extras page; the log says so. (The owner numbers page needs no table.)
USE malaeb_db;

-- What a court offers with a booking (padel rackets, balls, water...) and at
-- what price. One row per court and kind; the kinds are a fixed list so both
-- languages can name them (config/features.php, EXTRA_KINDS).
CREATE TABLE IF NOT EXISTS court_extras (
    extra_id   INT AUTO_INCREMENT PRIMARY KEY,
    court_id   INT NOT NULL,
    kind       VARCHAR(20) NOT NULL,
    price      DECIMAL(8,2) NOT NULL,
    max_qty    TINYINT UNSIGNED NOT NULL DEFAULT 10,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_extra_kind (court_id, kind),
    CONSTRAINT fk_extra_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE
);

-- What a booking came with, at the price of the day it was booked. Part of
-- the booking's total_price; the court has it ready at the time.
CREATE TABLE IF NOT EXISTS booking_extras (
    booking_id INT NOT NULL,
    extra_id   INT NOT NULL,
    kind       VARCHAR(20) NOT NULL,
    quantity   TINYINT UNSIGNED NOT NULL,
    unit_price DECIMAL(8,2) NOT NULL,
    PRIMARY KEY (booking_id, extra_id),
    CONSTRAINT fk_bextra_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
);
