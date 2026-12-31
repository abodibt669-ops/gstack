-- Run once on a database created before last-minute prices. Safe to re-run.
-- Until it has run no court offers them and no alerts are sent.
USE malaeb_db;

-- The owner's choice: when a free hour on this court is LAST_MINUTE_MINUTES
-- away, its price drops by LAST_MINUTE_PERCENT. Off until the owner turns it on.
ALTER TABLE courts ADD COLUMN IF NOT EXISTS last_minute TINYINT(1) NOT NULL DEFAULT 0 AFTER has_ac;

-- The player's choice: a text when such an hour comes up near their district,
-- for a sport on their card. Off until they turn it on.
ALTER TABLE player_profiles ADD COLUMN IF NOT EXISTS deal_alerts TINYINT(1) NOT NULL DEFAULT 0 AFTER open_to_invites;

-- What the last-minute price took off a booking (kept for the owner's numbers).
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS last_minute_off DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER total_price;

-- The alerts sent, so a player hears about one hour once, and at most
-- LAST_MINUTE_ALERTS_PER_DAY times a day.
CREATE TABLE IF NOT EXISTS last_minute_alerts (
    alert_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    court_id   INT NOT NULL,
    slot_at    DATETIME NOT NULL,
    sent_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_lm_once (user_id, court_id, slot_at),
    INDEX idx_lm_user_day (user_id, sent_at),
    CONSTRAINT fk_lm_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_lm_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE
);
