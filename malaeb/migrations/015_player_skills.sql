-- Run once on a database created before skill ratings on the player card.
-- Safe to re-run. Needs 008 (and 014 for the photo). Until it has run, the
-- rating step is stars as before and the card shows no skills; the log says so.
--
-- DROP COLUMN IF EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF EXISTS from those lines and run this file once.
USE malaeb_db;

-- After a match, the people who played rate each other on six skills of
-- that sport (includes/players.php, PLAYER_SKILLS), 1 to 5 each. A card
-- shows each skill's average, and its overall number is the average of the
-- six, once RATING_MIN_SHOWN people have rated the player in that sport.
-- Nobody sees who gave which score.
CREATE TABLE IF NOT EXISTS player_skill_ratings (
    skill_rating_id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id      INT NOT NULL,
    rater_id        INT NOT NULL,
    rated_id        INT NOT NULL,
    sport           VARCHAR(20) NOT NULL,
    skill           VARCHAR(20) NOT NULL,
    score           TINYINT UNSIGNED NOT NULL,
    created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_skill_rating (booking_id, rater_id, rated_id, skill),
    INDEX idx_skill_rated (rated_id, sport),
    CONSTRAINT fk_skill_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_skill_rater FOREIGN KEY (rater_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_skill_rated FOREIGN KEY (rated_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- The card keeps no age: remove the birth date from any copy that has it.
ALTER TABLE player_profiles
    DROP COLUMN IF EXISTS birth_date,
    DROP COLUMN IF EXISTS show_age;
