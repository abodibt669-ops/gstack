-- Run once on a database created before company packages. Safe to re-run.
-- Until it has run there is no company page, and nothing else changes.
USE malaeb_db;

-- A company account: one Wagti user manages it. The admin approves it before
-- it can book; a rejected or suspended company can't book.
CREATE TABLE IF NOT EXISTS companies (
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
CREATE TABLE IF NOT EXISTS company_invoices (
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

-- A company's weekly booking is a weekly booking (booking_series) whose weeks
-- are confirmed at once with payment_id 'invoice' and are paid on the monthly
-- invoice. company_id marks both.
ALTER TABLE booking_series ADD COLUMN IF NOT EXISTS company_id INT NULL AFTER user_id;
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS company_id INT NULL AFTER series_id;
ALTER TABLE bookings ADD INDEX IF NOT EXISTS idx_booking_company (company_id, booking_date);
