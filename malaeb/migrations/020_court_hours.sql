-- Run once on a database created before owners could set opening hours. Safe to re-run.
-- Until it has run (and for every court whose owner has not set hours yet) a
-- court can be booked at any time, as before.
USE malaeb_db;

-- When a court is open, one row per day of the week (0 = Sunday ... 6 =
-- Saturday, as PHP's date('w')). A court with no rows has no set hours. An
-- owner who sets hours saves all seven days; a day off is a row with
-- is_closed = 1. Same time rules as a booking: closes_at past 24:00 when the
-- court stays open after midnight (4 PM to 3 AM is 16:00:00 to 27:00:00, and
-- the hours after midnight belong to the day it opened). At most 24 hours.
CREATE TABLE IF NOT EXISTS court_hours (
    court_id   INT NOT NULL,
    weekday    TINYINT NOT NULL,
    is_closed  TINYINT(1) NOT NULL DEFAULT 0,
    opens_at   TIME NOT NULL DEFAULT '00:00:00',
    closes_at  TIME NOT NULL DEFAULT '24:00:00',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (court_id, weekday),
    CONSTRAINT fk_hours_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_hours_day CHECK (weekday BETWEEN 0 AND 6),
    CONSTRAINT chk_hours_times CHECK (is_closed = 1 OR (closes_at > opens_at AND closes_at <= ADDTIME(opens_at, '24:00:00')))
);
