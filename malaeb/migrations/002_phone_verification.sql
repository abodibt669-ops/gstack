-- Run once on a database created before the phone code step existed.
--
-- Every account that exists when this runs is marked verified, so nobody
-- who could log in yesterday is stopped at a code screen today. Only
-- accounts created after it go through the code step.
--
-- Safe to re-run: the marking only happens while phone_codes does not exist
-- yet, i.e. on the first run. A second run leaves alone everyone who signed
-- up in between and has not typed their code.
USE malaeb_db;

-- ADD COLUMN IF NOT EXISTS is MariaDB syntax (XAMPP ships MariaDB). On MySQL 8,
-- remove the words IF NOT EXISTS and run this file once.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS phone_verified_at TIMESTAMP NULL DEFAULT NULL AFTER role;

UPDATE users SET phone_verified_at = CURRENT_TIMESTAMP
WHERE phone_verified_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_codes');

-- One-time codes sent to confirm a customer's mobile number (includes/otp.php).
-- Only a hash of each code is kept. Rows older than a day are purged.
CREATE TABLE IF NOT EXISTS phone_codes (
    code_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    phone      VARCHAR(20) NOT NULL,
    ip         VARCHAR(45) NOT NULL,
    code_hash  CHAR(64)    NOT NULL,
    attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME    NOT NULL,
    used_at    TIMESTAMP   NULL DEFAULT NULL,
    INDEX idx_user (user_id, code_id),
    INDEX idx_ip_time (ip, created_at),
    CONSTRAINT fk_code_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);
