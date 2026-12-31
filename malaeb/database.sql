-- ============================================================
--  DEMO DATABASE — for your own machine (XAMPP) only.
--  It DROPS all tables and creates demo accounts with public passwords
--  (admin123 / pass1234). NEVER import this on the real server:
--  use schema.sql there instead (see SERVER_SETUP.md).
-- ============================================================
-- Wagti database
-- The schema keeps the malaeb_db name and the MALAEB_* environment variables:
-- those are internal identifiers, and renaming them would mean every existing
-- install had to re-import and reconfigure for a change nobody can see.
CREATE DATABASE IF NOT EXISTS malaeb_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE malaeb_db;

DROP TABLE IF EXISTS last_minute_alerts;
DROP TABLE IF EXISTS booking_coaches;
DROP TABLE IF EXISTS coaches;
DROP TABLE IF EXISTS company_invoices;
DROP TABLE IF EXISTS companies;
DROP TABLE IF EXISTS dust_storms;
DROP TABLE IF EXISTS court_special_hours;
DROP TABLE IF EXISTS court_hours;
DROP TABLE IF EXISTS court_closures;
DROP TABLE IF EXISTS court_prices;
DROP TABLE IF EXISTS booking_series;
DROP TABLE IF EXISTS player_points;
DROP TABLE IF EXISTS player_ratings;
DROP TABLE IF EXISTS player_sports;
DROP TABLE IF EXISTS player_profiles;
DROP TABLE IF EXISTS player_invites;
DROP TABLE IF EXISTS team_requests;
DROP TABLE IF EXISTS tournament_matches;
DROP TABLE IF EXISTS tournament_nights;
DROP TABLE IF EXISTS tournament_teams;
DROP TABLE IF EXISTS tournaments;
DROP TABLE IF EXISTS booking_credits;
DROP TABLE IF EXISTS refunds;
DROP TABLE IF EXISTS booking_extras;
DROP TABLE IF EXISTS court_extras;
DROP TABLE IF EXISTS player_skill_ratings;
DROP TABLE IF EXISTS team_challenges;
DROP TABLE IF EXISTS team_members;
DROP TABLE IF EXISTS teams;
DROP TABLE IF EXISTS player_reports;
DROP TABLE IF EXISTS player_blocks;
DROP TABLE IF EXISTS friendships;
DROP TABLE IF EXISTS match_no_shows;
DROP TABLE IF EXISTS waitlist;
DROP TABLE IF EXISTS group_shares;
DROP TABLE IF EXISTS booking_groups;
DROP TABLE IF EXISTS phone_codes;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS courts;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    user_id    INT AUTO_INCREMENT PRIMARY KEY,
    full_name  VARCHAR(100) NOT NULL,
    email      VARCHAR(120) NOT NULL UNIQUE,
    password   VARCHAR(255) NOT NULL,
    phone      VARCHAR(20),
    role       ENUM('admin','owner','customer') NOT NULL DEFAULT 'customer',
    -- When the customer proved they own this number by typing the code sent
    -- to it (see includes/otp.php). NULL = not yet: the account exists but
    -- cannot log in past verify.php. Accounts made with tools/create_user.php
    -- are set at creation, since whoever runs that is already trusted.
    phone_verified_at TIMESTAMP NULL DEFAULT NULL,
    -- A code sent by email was typed back (migrations/013_email_codes.sql).
    email_verified_at TIMESTAMP NULL DEFAULT NULL,
    -- The IP a self-service sign-up came from (NULL for accounts made with
    -- tools/create_user.php). Used to limit how many accounts one connection
    -- can create (register.php) and when looking into abuse.
    created_ip VARCHAR(45) NULL DEFAULT NULL,
    -- Goes up by one whenever the password changes. A session signed in under
    -- an older value is ended on its next request (includes/auth.php), so a
    -- password reset signs out everyone else who was in the account.
    session_epoch INT UNSIGNED NOT NULL DEFAULT 0,
    -- Invite a friend (migrations/028_referrals.sql): this user's invite code,
    -- who invited them, and when that invite earned its credit.
    ref_code      CHAR(8) NULL DEFAULT NULL,
    referred_by   INT NULL DEFAULT NULL,
    referral_done_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_created_ip (created_ip, created_at),
    UNIQUE INDEX uq_ref_code (ref_code)
);

-- Demo accounts count as already verified, so they log straight in.
INSERT INTO users (full_name, email, password, phone, role, phone_verified_at) VALUES
('System Admin',      'admin@wagti.com',  '$2y$12$UFJ6qMhtEZeDBq.jIzIgjuVxmJkpukIilMHLplI.0IDcjLxoLv0nm', '0500000000', 'admin', CURRENT_TIMESTAMP),
('Saud Alqahtani',    'saud@example.com',  '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0551112222', 'customer', CURRENT_TIMESTAMP),
('Mohammed Alharbi',  'mohd@example.com',  '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0553334444', 'customer', CURRENT_TIMESTAMP),
('Fahad Alotaibi',    'fahad@example.com', '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0555556666', 'customer', CURRENT_TIMESTAMP),
('Nawaf Aldossari',   'nawaf@example.com', '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0557778888', 'customer', CURRENT_TIMESTAMP),
('Yousef Alshehri',   'yousef@example.com','$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0559990000', 'customer', CURRENT_TIMESTAMP),
('Khalid Al Nakheel', 'khalid@courts.com', '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0561234567', 'owner', CURRENT_TIMESTAMP),
('Rakan Padel Group', 'rakan@courts.com',  '$2y$12$LrYa8W.U3ybulhTu01CcLOe9bPtAwvEs0KP5g/VuoM049H9fdf2Y.', '0567654321', 'owner', CURRENT_TIMESTAMP);

CREATE TABLE courts (
    court_id       INT AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    sport_type     ENUM('Football','Padel','Basketball','Volleyball','Tennis') NOT NULL,
    location       VARCHAR(150) NOT NULL,
    price_per_hour DECIMAL(8,2) NOT NULL,
    status         ENUM('available','maintenance') NOT NULL DEFAULT 'available',
    -- Shown on the court's card and page (migrations/025_court_amenities.sql).
    is_covered     TINYINT(1) NOT NULL DEFAULT 0,
    has_ac         TINYINT(1) NOT NULL DEFAULT 0,
    -- The owner's last-minute price is on (migrations/029_last_minute.sql).
    last_minute    TINYINT(1) NOT NULL DEFAULT 0,
    -- Which owner lists this court. NULL means unclaimed (an admin-created
    -- court, or one whose owner account was removed).
    owner_id       INT NULL,
    is_published   TINYINT(1) NOT NULL DEFAULT 1,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_sport_price (sport_type, price_per_hour),
    INDEX idx_owner (owner_id),
    -- ON DELETE SET NULL on purpose. CASCADE here would mean removing an owner
    -- account silently deleted their courts, and the bookings hanging off those
    -- courts with them. The court survives, unclaimed, for an admin to reassign.
    CONSTRAINT fk_court_owner FOREIGN KEY (owner_id) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT chk_court_price CHECK (price_per_hour > 0)
);

-- owner_id 7 = Khalid Al Nakheel, 8 = Rakan Padel Group (the two seed owners).
INSERT INTO courts (name, sport_type, location, price_per_hour, status, owner_id) VALUES
('Al Nakheel Football Field',  'Football',   'Al Nakheel District, Riyadh',  180.00, 'available', 7),
('Padel Pro Court 1',          'Padel',      'Al Olaya District, Riyadh',    120.00, 'available', 8),
('Padel Pro Court 2',          'Padel',      'Al Olaya District, Riyadh',    120.00, 'available', 8),
('Slam Basketball Court',      'Basketball', 'Al Malqa District, Riyadh',     90.00, 'available', 7),
('Beach Volleyball Arena',     'Volleyball', 'Al Yasmin District, Riyadh',    75.00, 'available', 8),
('Center Court Tennis',        'Tennis',     'Diplomatic Quarter, Riyadh',   100.00, 'maintenance', 7);

CREATE TABLE bookings (
    booking_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    court_id     INT NOT NULL,
    booking_date DATE NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    total_price  DECIMAL(8,2) NOT NULL,
    -- What the last-minute price took off (migrations/029_last_minute.sql).
    last_minute_off DECIMAL(8,2) NOT NULL DEFAULT 0,
    status       ENUM('pending','confirmed','cancelled') NOT NULL DEFAULT 'pending',

    -- Two separate references, because they are two different things and the
    -- payment check needs both to still be readable afterwards:
    --   invoice_ref  the invoice we asked the gateway to create for this
    --                booking, written when the customer is sent off to pay.
    --                The callback compares the returned payment against this
    --                to prove the payment belongs to THIS booking.
    --   payment_id   the payment that actually settled it, written only once
    --                the payment has been verified.
    -- Keeping one column for both would mean confirming a booking overwrote
    -- the very value the check was made against, leaving no way to audit
    -- afterwards which invoice a payment answered.
    invoice_ref  VARCHAR(64) NULL,
    payment_id   VARCHAR(64) NULL,
    -- How long an unpaid booking keeps its slot beyond PENDING_HOLD_MINUTES.
    -- Only group bookings set it (includes/groups.php): once the organiser has
    -- paid their share, the slot is held while the friends pay theirs.
    hold_until   DATETIME NULL DEFAULT NULL,
    -- When the reminder before the time was sent (migrations/023_reminders.sql).
    reminded_at  TIMESTAMP NULL DEFAULT NULL,
    -- The fixed weekly booking this week belongs to (booking_series), if any.
    series_id    INT NULL DEFAULT NULL,
    -- A company's week, paid on its monthly invoice (migrations/026_companies.sql).
    company_id   INT NULL DEFAULT NULL,
    -- The refund policy (includes/refunds.php): moves used (one is free), and
    -- when and why the booking was cancelled.
    moves_used    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    cancelled_at  DATETIME NULL DEFAULT NULL,
    cancel_reason ENUM('customer','court','weather','fault','unfilled') NULL DEFAULT NULL,
    -- A booking the owner added for a phone / WhatsApp / walk-in customer
    -- (payment_id 'outside', migrations/021_manual_bookings.sql).
    guest_name   VARCHAR(80) NULL DEFAULT NULL,
    guest_phone  VARCHAR(20) NULL DEFAULT NULL,
    came_by      ENUM('phone','whatsapp','door') NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE CASCADE,
    FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,

    -- The "is this slot already taken?" check runs on every booking attempt and
    -- filters on exactly these three columns. Without an index MySQL reads the
    -- whole table each time.
    INDEX idx_court_date_status (court_id, booking_date, status),
    -- "My bookings" sorts by date for one user.
    INDEX idx_user_date (user_id, booking_date),
    INDEX idx_series (series_id),
    INDEX idx_booking_company (company_id, booking_date),

    -- A booking that ends before it starts should not be storable at all, no
    -- matter which page (or which future script) writes it.
    CONSTRAINT chk_times CHECK (end_time > start_time),
    CONSTRAINT chk_price CHECK (total_price >= 0)
);

-- Dates are relative to the day this file is imported, so the sample data is
-- always current: a few upcoming bookings you can edit or cancel, plus one in
-- the past and one already cancelled.
INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status) VALUES
(2, 1, CURDATE() + INTERVAL 1 DAY,  '18:00:00', '20:00:00', 360.00, 'confirmed'),
(3, 2, CURDATE() + INTERVAL 2 DAY,  '19:00:00', '20:00:00', 120.00, 'confirmed'),
(4, 4, CURDATE() + INTERVAL 3 DAY,  '17:00:00', '19:00:00', 180.00, 'confirmed'),
(5, 5, CURDATE() + INTERVAL 4 DAY,  '16:00:00', '17:00:00',  75.00, 'confirmed'),
(6, 3, CURDATE() + INTERVAL 5 DAY,  '20:00:00', '22:00:00', 240.00, 'confirmed'),
(2, 3, CURDATE() + INTERVAL 6 DAY,  '20:00:00', '22:00:00', 240.00, 'confirmed'),
(2, 1, CURDATE() - INTERVAL 7 DAY,  '18:00:00', '19:00:00', 180.00, 'confirmed'),
(2, 2, CURDATE() + INTERVAL 2 DAY,  '18:00:00', '19:00:00', 120.00, 'cancelled');

-- Failed logins, used to slow down password guessing (see includes/throttle.php).
-- Rows older than a day are purged automatically.
CREATE TABLE login_attempts (
    attempt_id   INT AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(120) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_email_time (email, attempted_at),
    INDEX idx_ip_time (ip, attempted_at)
);

-- One-time codes sent to confirm a customer's mobile number (includes/otp.php).
-- Only a hash of each code is kept. Rows older than a day are purged.
CREATE TABLE phone_codes (
    code_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    -- What the code is for. A sign-up code never works for a password reset,
    -- or the reverse (see OTP_PURPOSES in includes/otp.php).
    purpose    ENUM('signup','reset') NOT NULL DEFAULT 'signup',
    -- How it went out (WAGTI_CODE_CHANNEL), and the address for an email code.
    channel    ENUM('sms','email') NOT NULL DEFAULT 'sms',
    phone      VARCHAR(20) NOT NULL,
    email      VARCHAR(100) NULL DEFAULT NULL,
    ip         VARCHAR(45) NOT NULL,
    code_hash  CHAR(64)    NOT NULL,
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME    NOT NULL,
    used_at    TIMESTAMP   NULL DEFAULT NULL,
    INDEX idx_user_purpose (user_id, purpose, code_id),
    INDEX idx_ip_time (ip, created_at),
    CONSTRAINT fk_code_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A booking shared by several players, each paying their own part.
CREATE TABLE booking_groups (
    group_id      INT AUTO_INCREMENT PRIMARY KEY,
    booking_id    INT NOT NULL,
    -- The secret in the link the organiser sends to friends (group.php?t=...).
    token         CHAR(32) NOT NULL,
    players       TINYINT UNSIGNED NOT NULL,
    -- Shares in halalas. The organiser's takes any rounding left over, so the
    -- shares always add up to exactly the booking's price.
    first_halalas INT UNSIGNED NOT NULL,
    share_halalas INT UNSIGNED NOT NULL,
    -- Friends can pay until this time (Riyadh time, like the bookings).
    pay_by        DATETIME NOT NULL,
    -- What happens if not everyone has paid by then (config/groups.php), kept
    -- as it was when the group was made, so changing the setting later never
    -- changes the rules for groups already under way.
    unpaid_policy ENUM('organizer','cancel') NOT NULL,
    -- An open match (migrations/016): the organiser's level when they opened it.
    open_level    TINYINT UNSIGNED NULL DEFAULT NULL,
    opened_at     TIMESTAMP NULL DEFAULT NULL,
    -- When the organiser was told the deadline had passed (once).
    reminded_at   TIMESTAMP NULL DEFAULT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_group_booking (booking_id),
    UNIQUE KEY uq_group_token (token),
    CONSTRAINT fk_group_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT chk_group_players CHECK (players BETWEEN 2 AND 50)
);

-- One payment towards a group: a player's own share, or the organiser paying
-- for several places at once (covers > 1).
CREATE TABLE group_shares (
    share_id       INT AUTO_INCREMENT PRIMARY KEY,
    group_id       INT NOT NULL,
    user_id        INT NOT NULL,
    covers         TINYINT UNSIGNED NOT NULL DEFAULT 1,
    amount_halalas INT UNSIGNED NOT NULL,
    -- Points that paid part of this share, what they took off, and who pays for it.
    points_used      INT UNSIGNED NOT NULL DEFAULT 0,
    discount_halalas INT UNSIGNED NOT NULL DEFAULT 0,
    discount_paid_by ENUM('wagti','owner') NULL DEFAULT NULL,
    status         ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
    -- Same pair as on bookings: the invoice made for this share, and the
    -- payment that settled it.
    invoice_ref    VARCHAR(64) NULL,
    payment_id     VARCHAR(64) NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at        TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_share_group (group_id, status),
    INDEX idx_share_user (user_id, status),
    CONSTRAINT fk_share_group FOREIGN KEY (group_id) REFERENCES booking_groups(group_id) ON DELETE CASCADE,
    CONSTRAINT fk_share_user  FOREIGN KEY (user_id)  REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_share_covers CHECK (covers >= 1)
);

-- Customers waiting for a time that is already booked. When it frees up they
-- get a text and a note on the site (includes/waitlist.php).
CREATE TABLE waitlist (
    wait_id      INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    court_id     INT NOT NULL,
    booking_date DATE NOT NULL,
    start_time   TIME NOT NULL,
    end_time     TIME NOT NULL,
    -- waiting: slot taken; notified: told it is free; removed: left the list
    -- (or booked it).
    status       ENUM('waiting','notified','removed') NOT NULL DEFAULT 'waiting',
    notified_at  TIMESTAMP NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wait (user_id, court_id, booking_date, start_time, end_time),
    INDEX idx_wait_slot (court_id, booking_date, status),
    INDEX idx_wait_user (user_id, status),
    CONSTRAINT fk_wait_user  FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE CASCADE,
    CONSTRAINT fk_wait_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_wait_times CHECK (end_time > start_time)
);

-- A cheaper price for some hours of some days ("quiet hours"), set by the
-- court's owner. Hours outside every rule cost the court's own price.
CREATE TABLE court_prices (
    price_id       INT AUTO_INCREMENT PRIMARY KEY,
    court_id       INT NOT NULL,
    days           SET('sun','mon','tue','wed','thu','fri','sat') NOT NULL,
    start_time     TIME NOT NULL,
    end_time       TIME NOT NULL,
    price_per_hour DECIMAL(8,2) NOT NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_price_court (court_id),
    CONSTRAINT fk_price_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_price_times CHECK (end_time > start_time),
    CONSTRAINT chk_price_positive CHECK (price_per_hour > 0)
);

-- A booking made once for the same time every week (الحجز الثابت). Each week
-- is an ordinary row in bookings, pointing back here; the series is paid in
-- one go, and each week can be cancelled on its own or the rest stopped.
CREATE TABLE booking_series (
    series_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    company_id  INT NULL DEFAULT NULL,
    court_id    INT NOT NULL,
    start_time  TIME NOT NULL,
    end_time    TIME NOT NULL,
    first_date  DATE NOT NULL,
    weeks       TINYINT UNSIGNED NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    status      ENUM('pending','confirmed','stopped','cancelled') NOT NULL DEFAULT 'pending',
    invoice_ref VARCHAR(64) NULL,
    payment_id  VARCHAR(64) NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_series_user (user_id),
    CONSTRAINT fk_series_user  FOREIGN KEY (user_id)  REFERENCES users(user_id)  ON DELETE CASCADE,
    CONSTRAINT fk_series_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT chk_series_weeks CHECK (weeks BETWEEN 2 AND 52)
);

-- A player's card: where they play from, and whether teams may invite them.
CREATE TABLE player_profiles (
    user_id         INT PRIMARY KEY,
    -- One of the districts in config/districts.php, used for "nearby".
    district        VARCHAR(60) NULL DEFAULT NULL,
    open_to_invites TINYINT(1) NOT NULL DEFAULT 1,
    -- A text about last-minute prices nearby (migrations/029_last_minute.sql).
    deal_alerts     TINYINT(1) NOT NULL DEFAULT 0,
    -- The fuller card (migrations/014_player_card_details.sql): all optional,
    -- each shown to other players only if show_* says so.
    photo           CHAR(36) NULL DEFAULT NULL,
    preferred_side  ENUM('right','left','both') NULL DEFAULT NULL,
    bio             VARCHAR(160) NULL DEFAULT NULL,
    show_photo      TINYINT(1) NOT NULL DEFAULT 0,
    show_side       TINYINT(1) NOT NULL DEFAULT 1,
    show_bio        TINYINT(1) NOT NULL DEFAULT 1,
    show_in_ranking TINYINT(1) NOT NULL DEFAULT 0,
    updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- What they play: one row per sport, with their position and level.
CREATE TABLE player_sports (
    user_id  INT NOT NULL,
    sport    ENUM('Football','Padel','Basketball','Volleyball','Tennis') NOT NULL,
    position VARCHAR(20) NOT NULL,
    level    ENUM('beginner','intermediate','advanced') NOT NULL,
    PRIMARY KEY (user_id, sport),
    INDEX idx_sport_position (sport, position),
    CONSTRAINT fk_psport_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- After a match, the players in it rate each other, 1 to 5 stars, once each.
CREATE TABLE player_ratings (
    rating_id  INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    rater_id   INT NOT NULL,
    rated_id   INT NOT NULL,
    stars      TINYINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rating (booking_id, rater_id, rated_id),
    INDEX idx_rated (rated_id),
    CONSTRAINT fk_rating_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_rater FOREIGN KEY (rater_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_rating_rated FOREIGN KEY (rated_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_rating_stars CHECK (stars BETWEEN 1 AND 5),
    CONSTRAINT chk_rating_self CHECK (rater_id <> rated_id)
);

-- Each player's points, as a ledger: + for a match played, - when points pay
-- part of their own share. booking_id / share_id are 0 when they don't apply,
-- so the unique key stops the same match (or share) counting twice.
CREATE TABLE player_points (
    entry_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    points     INT NOT NULL,
    reason     ENUM('match','discount') NOT NULL,
    booking_id INT NOT NULL DEFAULT 0,
    share_id   INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_points_once (user_id, reason, booking_id, share_id),
    INDEX idx_points_user (user_id),
    CONSTRAINT fk_points_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A group booking that needs a player for one position.
CREATE TABLE team_requests (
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
CREATE TABLE player_invites (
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

-- A small tournament an owner runs on one of their courts. Opening it books
-- the court for its time (booking_id, a confirmed booking of 0 SAR in the
-- owner's name), so nobody else can book over it.
CREATE TABLE tournaments (
    tournament_id INT AUTO_INCREMENT PRIMARY KEY,
    court_id      INT NOT NULL,
    owner_id      INT NOT NULL,
    booking_id    INT NULL DEFAULT NULL,
    name          VARCHAR(100) NOT NULL,
    kind          ENUM('day','monthly') NOT NULL DEFAULT 'day',
    district      VARCHAR(60) NULL DEFAULT NULL,
    league_month  CHAR(7) NULL DEFAULT NULL,
    play_date     DATE NOT NULL,
    start_time    TIME NOT NULL,
    end_time      TIME NOT NULL,
    match_minutes SMALLINT UNSIGNED NULL DEFAULT NULL,
    team_size     TINYINT UNSIGNED NOT NULL,
    max_teams     TINYINT UNSIGNED NOT NULL,
    fee_halalas   INT UNSIGNED NOT NULL,
    register_by   DATETIME NOT NULL,
    scheduled_at  DATETIME NULL DEFAULT NULL,
    status        ENUM('open','cancelled') NOT NULL DEFAULT 'open',
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tournament_date (play_date, status),
    CONSTRAINT fk_tournament_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE,
    CONSTRAINT fk_tournament_owner FOREIGN KEY (owner_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_tournament_times CHECK (end_time > start_time),
    CONSTRAINT chk_tournament_teams CHECK (max_teams BETWEEN 2 AND 64 AND team_size BETWEEN 1 AND 15)
);

-- A team in a tournament. Its captain registers it and pays the entry fee.
CREATE TABLE tournament_teams (
    team_id       INT AUTO_INCREMENT PRIMARY KEY,
    tournament_id INT NOT NULL,
    captain_id    INT NOT NULL,
    squad_id      INT NULL DEFAULT NULL,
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

-- Every refund the site makes, one row per refund. A payment can get more than
-- one (half on a late cancel, the other half if someone else books the time).
-- The unique key stops the same refund being made twice.
CREATE TABLE refunds (
    refund_id      INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT NOT NULL,
    payment_id     VARCHAR(64) NOT NULL,
    amount_halalas INT UNSIGNED NOT NULL,
    -- early: cancelled 24h+ ahead; late: cancelled later (half); rebooked: the
    -- other half, once someone else booked the time; court / weather / fault:
    -- the court called it off; no_place: paid, but the place had gone.
    reason         ENUM('early','late','rebooked','court','weather','fault','no_place') NOT NULL,
    booking_id     INT NOT NULL DEFAULT 0,
    share_id       INT NOT NULL DEFAULT 0,
    team_id        INT NOT NULL DEFAULT 0,
    status         ENUM('pending','done','failed') NOT NULL DEFAULT 'pending',
    gateway_ref    VARCHAR(64) NULL DEFAULT NULL,
    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    done_at        TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_refund_once (payment_id, reason, booking_id, share_id, team_id),
    INDEX idx_refund_user (user_id),
    INDEX idx_refund_booking (booking_id),
    CONSTRAINT fk_refund_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- 10% off the next booking, given when the court cancels a customer's booking.
-- applied_*: the checkout it is being used on (taken when that payment goes
-- through; free again if that checkout is abandoned).
CREATE TABLE booking_credits (
    credit_id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id           INT NOT NULL,
    -- 'court': percent off, the court cancelled. 'referral': a fixed amount,
    -- a friend's first game (migrations/028_referrals.sql); paid_by carries it.
    kind              ENUM('court','referral') NOT NULL DEFAULT 'court',
    percent           TINYINT UNSIGNED NOT NULL,
    amount_halalas    INT UNSIGNED NOT NULL DEFAULT 0,
    paid_by           ENUM('wagti','owner') NULL DEFAULT NULL,
    source_booking_id INT NOT NULL DEFAULT 0,
    applied_kind      ENUM('booking','series','share') NULL DEFAULT NULL,
    applied_id        INT NULL DEFAULT NULL,
    applied_halalas   INT UNSIGNED NOT NULL DEFAULT 0,
    used_at           TIMESTAMP NULL DEFAULT NULL,
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_credit_once (user_id, source_booking_id),
    INDEX idx_credit_user (user_id, used_at),
    CONSTRAINT fk_credit_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- What a court offers with a booking (padel rackets, balls, water...) and at
-- what price. One row per court and kind; the kinds are a fixed list so both
-- languages can name them (config/features.php, EXTRA_KINDS).
CREATE TABLE court_extras (
    extra_id   INT AUTO_INCREMENT PRIMARY KEY,
    court_id   INT NOT NULL,
    kind       VARCHAR(20) NOT NULL,
    price      DECIMAL(8,2) NOT NULL,
    max_qty    TINYINT UNSIGNED NOT NULL DEFAULT 10,
    active     TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_extra_kind (court_id, kind),
    CONSTRAINT fk_extra_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE
);

-- What a booking came with, at the price of the day it was booked. Part of
-- the booking's total_price; the court has it ready at the time.
CREATE TABLE booking_extras (
    booking_id INT NOT NULL,
    extra_id   INT NOT NULL,
    kind       VARCHAR(20) NOT NULL,
    quantity   TINYINT UNSIGNED NOT NULL,
    unit_price DECIMAL(8,2) NOT NULL,
    PRIMARY KEY (booking_id, extra_id),
    CONSTRAINT fk_bextra_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
);

-- After a match, the people who played rate each other on six skills of
-- that sport (includes/players.php, PLAYER_SKILLS), 1 to 5 each. A card
-- shows each skill's average, and its overall number is the average of the
-- six, once RATING_MIN_SHOWN people have rated the player in that sport.
-- Nobody sees who gave which score.
CREATE TABLE player_skill_ratings (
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

-- Friends: only between players who have played together, and only once the
-- other player says yes (includes/social.php). One row per pair, the lower
-- user id first.
CREATE TABLE friendships (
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
CREATE TABLE player_blocks (
    blocker_id INT NOT NULL,
    blocked_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (blocker_id, blocked_id),
    CONSTRAINT fk_block_blocker FOREIGN KEY (blocker_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_block_blocked FOREIGN KEY (blocked_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- A report about a player, for the admin to look at (admin/reports.php).
CREATE TABLE player_reports (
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
CREATE TABLE teams (
    team_id    INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(40) NOT NULL,
    sport      VARCHAR(20) NOT NULL,
    district   VARCHAR(60) NOT NULL,
    captain_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_team_rank (district, sport),
    CONSTRAINT fk_steam_captain FOREIGN KEY (captain_id) REFERENCES users(user_id) ON DELETE CASCADE
);

CREATE TABLE team_members (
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
CREATE TABLE team_challenges (
    challenge_id  INT AUTO_INCREMENT PRIMARY KEY,
    home_team_id  INT NOT NULL,
    away_team_id  INT NOT NULL,
    court_id      INT NOT NULL,
    play_date     DATE NOT NULL,
    start_time    TIME NOT NULL,
    end_time      TIME NOT NULL,
    status        ENUM('proposed','accepted','declined','cancelled','played','no_result') NOT NULL DEFAULT 'proposed',
    booking_id    INT NULL DEFAULT NULL,
    home_report   ENUM('home','away','draw') NULL DEFAULT NULL,
    away_report   ENUM('home','away','draw') NULL DEFAULT NULL,
    home_said_home SMALLINT UNSIGNED NULL DEFAULT NULL,
    home_said_away SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_said_home SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_said_away SMALLINT UNSIGNED NULL DEFAULT NULL,
    home_score     SMALLINT UNSIGNED NULL DEFAULT NULL,
    away_score     SMALLINT UNSIGNED NULL DEFAULT NULL,
    result        ENUM('home','away','draw') NULL DEFAULT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_challenge_home (home_team_id, status),
    INDEX idx_challenge_away (away_team_id, status),
    CONSTRAINT fk_challenge_home FOREIGN KEY (home_team_id) REFERENCES teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_away FOREIGN KEY (away_team_id) REFERENCES teams(team_id) ON DELETE CASCADE,
    CONSTRAINT fk_challenge_court FOREIGN KEY (court_id) REFERENCES courts(court_id) ON DELETE CASCADE
);

-- The match nights of a monthly tournament: the court is held for each one.
CREATE TABLE tournament_nights (
    tournament_id INT NOT NULL,
    play_date     DATE NOT NULL,
    booking_id    INT NOT NULL,
    PRIMARY KEY (tournament_id, play_date),
    CONSTRAINT fk_night_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(tournament_id) ON DELETE CASCADE,
    CONSTRAINT fk_night_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE
);

-- The matches of a monthly tournament. Each captain gives the score; it counts
-- only when both give the same one (home_score/away_score/result are then
-- set). Not agreed within RESULT_AGREE_DAYS: no result, it counts for no one.
CREATE TABLE tournament_matches (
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

-- After a game, a player can say a teammate did not come (rate.php). It
-- counts when two players of that game say so (or the only other player).
-- Used for the «never misses a match» title; a player who did not come
-- cannot rate that game.
CREATE TABLE match_no_shows (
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

-- An hour (or more) an owner closed on one court: booked by phone or at the
-- door, or closed for any other reason. Nobody can book it on the site
-- (migrations/019_court_closures.sql). Same time rules as a booking:
-- end_time past 24:00 when it runs past midnight.
CREATE TABLE court_closures (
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

-- When a court is open, one row per day of the week (0 = Sunday ... 6 =
-- Saturday) (migrations/020_court_hours.sql). No rows: no set hours, the court
-- can be booked at any time. A day off is is_closed = 1. closes_at is past
-- 24:00 when the court stays open after midnight (16:00:00 to 27:00:00).
CREATE TABLE court_hours (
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

-- Hours for a run of dates that replace the weekly hours on those dates:
-- Ramadan evenings, Eid days, a national holiday. Same time rules as
-- court_hours: closes_at past 24:00 after midnight, at most a day after
-- opening; the hours after midnight belong to the date it opened. A day off
-- is is_closed = 1. One court's periods never overlap.
CREATE TABLE court_special_hours (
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

-- A dust storm the owner (for their courts) or an admin (court_id NULL: every
-- court) marked for a time on one date. Bookings in it can be moved for free,
-- without using the usual free move and after its deadline, while the time
-- has not started. Same time rules as a booking (end_time past 24:00 after
-- midnight). Removing a storm sets removed_at; what was moved stays moved.
CREATE TABLE dust_storms (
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

-- A company account: one Wagti user manages it. The admin approves it before
-- it can book; a rejected or suspended company can't book.
CREATE TABLE companies (
    company_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL UNIQUE,
    name          VARCHAR(120) NOT NULL,
    cr_number     CHAR(10) NOT NULL,
    contact_phone VARCHAR(20) NOT NULL,
    status        ENUM('pending', 'approved', 'rejected', 'suspended') NOT NULL DEFAULT 'pending',
    reviewed_by   INT NULL,
    reviewed_at   TIMESTAMP NULL DEFAULT NULL,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_company_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_company_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL
);

-- One invoice a month per company, for that month's weeks (made on the 1st
-- of the next month), paid at a normal checkout.
CREATE TABLE company_invoices (
    invoice_id   INT AUTO_INCREMENT PRIMARY KEY,
    company_id   INT NOT NULL,
    month        CHAR(7) NOT NULL,                       -- 'YYYY-MM'
    weeks        INT NOT NULL,
    amount       DECIMAL(10,2) NOT NULL,                 -- the weeks' prices
    discount     DECIMAL(10,2) NOT NULL DEFAULT 0,       -- COMPANY_DISCOUNT_PERCENT of it
    status       ENUM('unpaid', 'paid') NOT NULL DEFAULT 'unpaid',
    due_date     DATE NOT NULL,
    invoice_ref  VARCHAR(64) NULL,
    payment_id   VARCHAR(64) NULL,
    issued_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at      TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_invoice_month (company_id, month),
    CONSTRAINT fk_invoice_company FOREIGN KEY (company_id) REFERENCES companies(company_id) ON DELETE CASCADE,
    CONSTRAINT chk_invoice_amount CHECK (amount >= 0 AND discount >= 0 AND discount <= amount)
);

-- A coach: a Wagti user the admin approved. Players book the court and the
-- coach together; the coach's fee per hour is added to the booking's price.
CREATE TABLE coaches (
    coach_id     INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL UNIQUE,
    sports       SET('Football', 'Padel', 'Basketball', 'Volleyball', 'Tennis') NOT NULL,
    fee_per_hour DECIMAL(8,2) NOT NULL,
    district     VARCHAR(60) NULL,
    bio          VARCHAR(200) NOT NULL DEFAULT '',
    status       ENUM('pending', 'approved', 'rejected', 'paused') NOT NULL DEFAULT 'pending',
    reviewed_by  INT NULL,
    reviewed_at  TIMESTAMP NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_coach_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_coach_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT chk_coach_fee CHECK (fee_per_hour >= 0)
);

-- The coach booked with a booking, and the fee for it (part of the
-- booking's total_price, which is what the customer pays; the court's
-- earnings leave it out).
CREATE TABLE booking_coaches (
    booking_id INT PRIMARY KEY,
    coach_id   INT NOT NULL,
    fee        DECIMAL(8,2) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_bc_coach (coach_id),
    CONSTRAINT fk_bc_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_bc_coach FOREIGN KEY (coach_id) REFERENCES coaches(coach_id) ON DELETE CASCADE
);

-- The alerts sent, so a player hears about one hour once, and at most
-- LAST_MINUTE_ALERTS_PER_DAY times a day.
CREATE TABLE last_minute_alerts (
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

-- A monthly tournament's entry is one of the player's Wagti teams (teams is made above).
ALTER TABLE tournament_teams ADD CONSTRAINT fk_tteam_squad FOREIGN KEY (squad_id) REFERENCES teams(team_id) ON DELETE SET NULL;

-- Sample data for the newer parts: two covered, air-conditioned padel courts
-- and a covered basketball court; one approved padel and tennis coach (Fahad);
-- a company waiting for the admin's approval (Mohammed's); and the last-minute
-- price turned on for Padel Pro Court 2. Nothing here is a real company, number
-- or person.
UPDATE courts SET is_covered = 1, has_ac = 1 WHERE court_id IN (2, 3);
UPDATE courts SET is_covered = 1 WHERE court_id = 4;
UPDATE courts SET last_minute = 1 WHERE court_id = 3;
INSERT INTO coaches (user_id, sports, fee_per_hour, district, bio, status, reviewed_by, reviewed_at) VALUES
(4, 'Padel,Tennis', 150.00, 'Al Olaya', 'Padel coach, beginners welcome', 'approved', 1, CURRENT_TIMESTAMP);
INSERT INTO companies (user_id, name, cr_number, contact_phone) VALUES
(3, 'Sample Trading Co', '1010000000', '0553334444');
