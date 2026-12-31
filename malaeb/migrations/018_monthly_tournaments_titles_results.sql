-- Run once on a database created before monthly district tournaments, titles
-- and confirmed results. Safe to re-run. Needs 010 and 017. Until it has run,
-- none of these show; the log says so.
USE malaeb_db;

-- A tournament is either one day (as before) or a monthly district tournament:
-- teams of one district play each other over a month's match nights, with the
-- schedule made automatically when registration closes (includes/leagues.php).
ALTER TABLE tournaments
    ADD COLUMN IF NOT EXISTS kind          ENUM('day','monthly') NOT NULL DEFAULT 'day' AFTER name,
    ADD COLUMN IF NOT EXISTS district      VARCHAR(60) NULL DEFAULT NULL AFTER kind,
    ADD COLUMN IF NOT EXISTS league_month  CHAR(7) NULL DEFAULT NULL AFTER district,
    ADD COLUMN IF NOT EXISTS match_minutes SMALLINT UNSIGNED NULL DEFAULT NULL AFTER end_time,
    ADD COLUMN IF NOT EXISTS scheduled_at  DATETIME NULL DEFAULT NULL AFTER register_by;

-- The match nights of a monthly tournament: the court is held for each one.
CREATE TABLE IF NOT EXISTS tournament_nights (
    tournament_id INT NOT NULL,
    play_date     DATE NOT NULL,
    booking_id    INT NOT NULL,
    PRIMARY KEY (tournament_id, play_date),
    CONSTRAINT fk_night_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(tournament_id) ON DELETE CASCADE,
    CONSTRAINT fk_night_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
);

-- In a monthly tournament, an entry is one of the player's Wagti teams.
ALTER TABLE tournament_teams ADD COLUMN IF NOT EXISTS squad_id INT NULL DEFAULT NULL AFTER captain_id;
SET @fk := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_tteam_squad');
SET @sql := IF(@fk = 0, 'ALTER TABLE tournament_teams ADD CONSTRAINT fk_tteam_squad FOREIGN KEY (squad_id) REFERENCES teams(team_id) ON DELETE SET NULL', 'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- The matches of a monthly tournament. Each captain gives the score; it counts
-- only when both give the same one (home_score/away_score/result are then
-- set). Not agreed within RESULT_AGREE_DAYS: no result, it counts for no one.
CREATE TABLE IF NOT EXISTS tournament_matches (
    match_id       INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id  INT NOT NULL,
    round          TINYINT UNSIGNED NOT NULL,
    home_entry     INT NOT NULL,
    away_entry     INT NOT NULL,
    play_date      DATE NOT NULL,
    start_time     TIME NOT NULL,
    end_time       TIME NOT NULL,
    home_said_home SMALLINT UNSIGNED NULL DEFAULT NULL,
    home_said_away SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_said_home SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_said_away SMALLINT UNSIGNED NULL DEFAULT NULL,
    home_score     SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_score     SMALLINT UNSIGNED NULL DEFAULT NULL,
    result         ENUM('home','away','draw') NULL DEFAULT NULL,
    status         ENUM('scheduled','played','no_result') NOT NULL DEFAULT 'scheduled',
    INDEX idx_tmatch_tournament (tournament_id, play_date, start_time),
    CONSTRAINT fk_tmatch_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(tournament_id) ON DELETE CASCADE,
    CONSTRAINT fk_tmatch_home FOREIGN KEY (home_entry) REFERENCES tournament_teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_tmatch_away FOREIGN KEY (away_entry) REFERENCES tournament_teams(team_id) ON DELETE CASCADE
);

-- Team challenges get scores too, given by each captain the same way.
ALTER TABLE team_challenges
    ADD COLUMN IF NOT EXISTS home_said_home SMALLINT UNSIGNED NULL DEFAULT NULL AFTER away_report,
    ADD COLUMN IF NOT EXISTS home_said_away SMALLINT UNSIGNED NULL DEFAULT NULL AFTER home_said_home,
    ADD COLUMN IF NOT EXISTS away_said_home SMALLINT UNSIGNED NULL DEFAULT NULL AFTER home_said_away,
    ADD COLUMN IF NOT EXISTS away_said_away SMALLINT UNSIGNED NULL DEFAULT NULL AFTER away_said_home,
    ADD COLUMN IF NOT EXISTS home_score     SMALLINT UNSIGNED NULL DEFAULT NULL AFTER away_said_away,
    ADD COLUMN IF NOT EXISTS away_score     SMALLINT UNSIGNED NULL DEFAULT NULL AFTER home_score;
ALTER TABLE team_challenges MODIFY status ENUM('proposed','accepted','declined','cancelled','played','no_result') NOT NULL DEFAULT 'proposed';

-- After a game, a player can say a teammate did not come (rate.php). It
-- counts when two players of that game say so (or the only other player).
-- Used for the «never misses a match» title; a player who did not come
-- cannot rate that game.
CREATE TABLE IF NOT EXISTS match_no_shows (
    booking_id  INT NOT NULL,
    reporter_id INT NOT NULL,
    player_id   INT NOT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (booking_id, reporter_id, player_id),
    INDEX idx_noshow_player (player_id, booking_id),
    CONSTRAINT fk_noshow_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_noshow_reporter FOREIGN KEY (reporter_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_noshow_player FOREIGN KEY (player_id) REFERENCES users(user_id) ON DELETE CASCADE
);
