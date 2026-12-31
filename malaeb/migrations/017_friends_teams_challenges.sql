-- Run once on a database created before friends, teams and team challenges.
-- Safe to re-run. Needs 005, 008, 009, 015 and 016. Until it has run, none
-- of these show; the log says so.
USE malaeb_db;

-- Friends: only between players who have played together, and only once the
-- other player says yes (includes/social.php). One row per pair, the lower
-- user id first.
CREATE TABLE IF NOT EXISTS friendships (
    user_low     INT NOT NULL,
    user_high    INT NOT NULL,
    requested_by INT NOT NULL,
    status       ENUM('pending','accepted') NOT NULL DEFAULT 'pending',
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    accepted_at  TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (user_low, user_high),
    INDEX idx_friend_high (user_high, status),
    CONSTRAINT fk_friend_low FOREIGN KEY (user_low) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_friend_high FOREIGN KEY (user_high) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A player blocked by another: no friend request, invite, team invite or
-- challenge between them, and neither shows in the other's lists.
CREATE TABLE IF NOT EXISTS player_blocks (
    blocker_id INT NOT NULL,
    blocked_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_id, blocked_id),
    CONSTRAINT fk_block_blocker FOREIGN KEY (blocker_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_block_blocked FOREIGN KEY (blocked_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A report about a player, for the admin to look at (admin/reports.php).
CREATE TABLE IF NOT EXISTS player_reports (
    report_id   INT AUTO_INCREMENT PRIMARY KEY,
    reporter_id INT NOT NULL,
    reported_id INT NOT NULL,
    reason      ENUM('abuse','no_show','fake','unsafe','other') NOT NULL,
    note        VARCHAR(300) NULL DEFAULT NULL,
    status      ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_report_status (status, created_at),
    CONSTRAINT fk_report_reporter FOREIGN KEY (reporter_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_report_reported FOREIGN KEY (reported_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A team: one sport, one district, a captain, and members who said yes.
CREATE TABLE IF NOT EXISTS teams (
    team_id    INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(40) NOT NULL,
    sport      VARCHAR(20) NOT NULL,
    district   VARCHAR(60) NOT NULL,
    captain_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_team_rank (district, sport),
    CONSTRAINT fk_steam_captain FOREIGN KEY (captain_id) REFERENCES users(user_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS team_members (
    team_id    INT NOT NULL,
    user_id    INT NOT NULL,
    status     ENUM('invited','member') NOT NULL DEFAULT 'invited',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (team_id, user_id),
    INDEX idx_member_user (user_id, status),
    CONSTRAINT fk_steam_member_team FOREIGN KEY (team_id) REFERENCES teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_steam_member_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A challenge between two teams of similar level. The challenger proposes a
-- court and time; once the other captain accepts, the challenger books it as
-- a group booking for both teams (booking_id). After the game each captain
-- reports the result from their side; it counts only when both agree.
CREATE TABLE IF NOT EXISTS team_challenges (
    challenge_id  INT AUTO_INCREMENT PRIMARY KEY,
    home_team_id  INT NOT NULL,
    away_team_id  INT NOT NULL,
    court_id      INT NOT NULL,
    play_date     DATE NOT NULL,
    start_time    TIME NOT NULL,
    end_time      TIME NOT NULL,
    status        ENUM('proposed','accepted','declined','cancelled','played') NOT NULL DEFAULT 'proposed',
    booking_id    INT NULL DEFAULT NULL,
    home_report   ENUM('home','away','draw') NULL DEFAULT NULL,
    away_report   ENUM('home','away','draw') NULL DEFAULT NULL,
    result        ENUM('home','away','draw') NULL DEFAULT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_challenge_home (home_team_id, status),
    INDEX idx_challenge_away (away_team_id, status),
    CONSTRAINT fk_challenge_home FOREIGN KEY (home_team_id) REFERENCES teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_away FOREIGN KEY (away_team_id) REFERENCES teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE
);
