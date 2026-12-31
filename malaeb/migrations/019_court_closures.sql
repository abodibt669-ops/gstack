-- Run once on a database created before owners could close an hour. Safe to re-run.
-- Until it has run, the owner has no "Close hours" page and nothing is closed;
-- the log says so. Bookings past midnight need no change to the tables: their
-- end_time is simply past 24:00 (23:00 to 01:00 is stored 23:00:00 to 25:00:00).
USE malaeb_db;

-- An hour (or more) the owner closed on one court: booked by phone or at the
-- door, or closed for any other reason. Nobody can book it on the site, alone,
-- as a group, weekly or for a tournament. Same time rules as a booking:
-- start_time on closed_date, end_time past 24:00 when it runs past midnight.
CREATE TABLE IF NOT EXISTS court_closures (
    closure_id  INT AUTO_INCREMENT PRIMARY KEY,
    court_id    INT NOT NULL,
    closed_date DATE NOT NULL,
    start_time  TIME NOT NULL,
    end_time    TIME NOT NULL,
    note        VARCHAR(80) NOT NULL DEFAULT '',
    created_by  INT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_closure_court_date (court_id, closed_date),
    CONSTRAINT fk_closure_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT fk_closure_user FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT chk_closure_times CHECK (end_time > start_time AND end_time <= '32:00:00')
);
