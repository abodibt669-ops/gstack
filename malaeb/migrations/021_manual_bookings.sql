-- Run once on a database created before owners could add a booking that came
-- by phone or WhatsApp. Safe to re-run. Until it has run the owner has no
-- "Add a booking" page; the log says so.
USE malaeb_db;

-- A booking the owner took outside Wagti (by phone, WhatsApp or at the door)
-- is an ordinary confirmed booking, so the hour can't be booked twice: its
-- payment_id is 'outside' (paid to the court, not through Wagti), user_id is
-- the court's owner, and the customer's name and number are kept here.
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS guest_name  VARCHAR(80) NULL AFTER cancel_reason,
    ADD COLUMN IF NOT EXISTS guest_phone VARCHAR(20) NULL AFTER guest_name,
    ADD COLUMN IF NOT EXISTS came_by     ENUM('phone', 'whatsapp', 'door') NULL AFTER guest_phone;
