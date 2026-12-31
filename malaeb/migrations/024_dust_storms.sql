-- Run once on a database created before dust storms could be marked. Safe to
-- re-run. Until it has run nobody can mark a storm and moves follow the usual
-- rule (one free move, up to MOVE_UNTIL_HOURS before).
USE malaeb_db;

-- A dust storm the owner (for their courts) or an admin (court_id NULL: every
-- court) marked for a time on one date. Bookings in it can be moved for free,
-- without using the usual free move and after its deadline, while the time
-- has not started. Same time rules as a booking (end_time past 24:00 after
-- midnight). Removing a storm sets removed_at; what was moved stays moved.
CREATE TABLE IF NOT EXISTS dust_storms (
    storm_id    INT AUTO_INCREMENT PRIMARY KEY,
    court_id    INT NULL,
    storm_date  DATE NOT NULL,
    start_time  TIME NOT NULL,
    end_time    TIME NOT NULL,
    created_by  INT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    removed_at  TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_storm_date (storm_date, court_id),
    CONSTRAINT fk_storm_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT fk_storm_user FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT chk_storm_times CHECK (end_time > start_time AND end_time <= '48:00:00')
);
