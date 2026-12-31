-- Run once on a database created before coaches. Safe to re-run. Until it has
-- run there is no coach page and the booking form offers no coach.
USE malaeb_db;

-- A coach: a Wagti user the admin approved. Players book the court and the
-- coach together; the coach's fee per hour is added to the booking's price.
CREATE TABLE IF NOT EXISTS coaches (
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
CREATE TABLE IF NOT EXISTS booking_coaches (
    booking_id INT PRIMARY KEY,
    coach_id   INT NOT NULL,
    fee        DECIMAL(8,2) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_bc_coach (coach_id),
    CONSTRAINT fk_bc_booking FOREIGN KEY (booking_id) REFERENCES bookings(booking_id) ON DELETE CASCADE,
    CONSTRAINT fk_bc_coach FOREIGN KEY (coach_id) REFERENCES coaches(coach_id) ON DELETE CASCADE
);
