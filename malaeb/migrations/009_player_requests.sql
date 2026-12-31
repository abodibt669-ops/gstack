-- Run once on a database created before «ناقصنا لاعب» (a team short of a
-- player). Safe to re-run. Needs 005 (groups) and 008 (player cards) first.
-- Until it has run, group bookings work as before, without the search.
USE malaeb_db;

-- A group booking that needs a player for one position.
CREATE TABLE IF NOT EXISTS team_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    group_id   INT NOT NULL,
    position   VARCHAR(20) NOT NULL,
    status     ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_request_group (group_id, status),
    CONSTRAINT fk_request_group FOREIGN KEY (group_id) REFERENCES booking_groups(group_id) ON DELETE CASCADE
);

-- A player invited to fill it. They join by paying their share through the
-- group's own link, like any friend.
CREATE TABLE IF NOT EXISTS player_invites (
    invite_id  INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    user_id    INT NOT NULL,
    status     ENUM('sent','declined') NOT NULL DEFAULT 'sent',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_invite (request_id, user_id),
    INDEX idx_invite_user (user_id, status),
    CONSTRAINT fk_invite_request FOREIGN KEY (request_id) REFERENCES team_requests(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_invite_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);
