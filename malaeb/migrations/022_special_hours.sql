-- Run once on a database created before courts had special opening hours
-- (Ramadan, Eid). Safe to re-run. Until it has run, only the weekly hours
-- (020) apply and the owner's hours page has no "Special hours" part.
USE malaeb_db;

-- Hours for a run of dates that replace the weekly hours on those dates:
-- Ramadan evenings, Eid days, a national holiday. Same time rules as
-- court_hours: closes_at past 24:00 after midnight, at most a day after
-- opening; the hours after midnight belong to the date it opened. A day off
-- is is_closed = 1. One court's periods never overlap.
CREATE TABLE IF NOT EXISTS court_special_hours (
    special_id  INT AUTO_INCREMENT PRIMARY KEY,
    court_id    INT NOT NULL,
    kind        ENUM('ramadan', 'eid_fitr', 'eid_adha', 'national', 'other') NOT NULL DEFAULT 'other',
    from_date   DATE NOT NULL,
    to_date     DATE NOT NULL,
    is_closed   TINYINT(1) NOT NULL DEFAULT 0,
    opens_at    TIME NOT NULL DEFAULT '00:00:00',
    closes_at   TIME NOT NULL DEFAULT '24:00:00',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_special_court (court_id, to_date),
    CONSTRAINT fk_special_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_special_dates CHECK (to_date >= from_date),
    CONSTRAINT chk_special_times CHECK (is_closed = 1 OR (closes_at > opens_at AND closes_at <= ADDTIME(opens_at, '24:00:00')))
);
