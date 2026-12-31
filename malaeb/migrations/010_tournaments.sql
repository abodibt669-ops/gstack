-- Run once on a database created before tournaments. Safe to re-run. Until it
-- has run, there are no tournaments and nothing else changes.
USE malaeb_db;

-- A small tournament an owner runs on one of their courts. Opening it books
-- the court for its time (booking_id, a confirmed booking of 0 SAR in the
-- owner's name), so nobody else can book over it.
CREATE TABLE IF NOT EXISTS tournaments (
    tournament_id INT AUTO_INCREMENT PRIMARY KEY,
    court_id      INT NOT NULL,
    owner_id      INT NOT NULL,
    booking_id    INT NULL DEFAULT NULL,
    name          VARCHAR(100) NOT NULL,
    play_date     DATE NOT NULL,
    start_time    TIME NOT NULL,
    end_time      TIME NOT NULL,
    team_size     TINYINT UNSIGNED NOT NULL,
    max_teams     TINYINT UNSIGNED NOT NULL,
    fee_halalas   INT UNSIGNED NOT NULL,
    register_by   DATETIME NOT NULL,
    status        ENUM('open','cancelled') NOT NULL DEFAULT 'open',
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tournament_date (play_date, status),
    CONSTRAINT fk_tournament_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_owner FOREIGN KEY (owner_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_tournament_times CHECK (end_time > start_time),
    CONSTRAINT chk_tournament_teams CHECK (max_teams BETWEEN 2 AND 64 AND team_size BETWEEN 1 AND 15)
);

-- A team in a tournament. Its captain registers it and pays the entry fee.
CREATE TABLE IF NOT EXISTS tournament_teams (
    team_id       INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    captain_id    INT NOT NULL,
    team_name     VARCHAR(60) NOT NULL,
    status        ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
    invoice_ref   VARCHAR(64) NULL,
    payment_id    VARCHAR(64) NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at       TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_team_name (tournament_id, team_name),
    INDEX idx_team_tournament (tournament_id, status),
    CONSTRAINT fk_team_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(tournament_id) ON DELETE CASCADE,
    CONSTRAINT fk_team_captain FOREIGN KEY (captain_id) REFERENCES users(user_id) ON DELETE CASCADE
);
