-- Run once on a database created before time-based prices. Safe to re-run.
-- Until it has run, every hour costs the court's one price, as before.
USE malaeb_db;

-- A cheaper price for some hours of some days ("quiet hours"), set by the
-- court's owner. Hours outside every rule cost the court's own price.
CREATE TABLE IF NOT EXISTS court_prices (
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
