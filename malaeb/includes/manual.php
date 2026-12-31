<?php
// ============================================================
//  includes/manual.php — a booking the owner took outside Wagti.
//
//  A customer books by phone, WhatsApp or at the door. The owner adds it on
//  owner/manual.php with the customer's name, the time and the price, and it
//  becomes an ordinary confirmed booking: slot_clash() (includes/slots.php)
//  sees it like any other, so the hour can't be booked twice on the site,
//  alone, as a group, weekly, for a tournament or from the waiting list.
//
//  It is paid to the court, not through Wagti (payment_id 'outside'): nothing
//  is refunded through the gateway when it is cancelled, no Wagti text goes to
//  the owner about it, and the owner's earnings show it apart from what came
//  through Wagti. Its user_id is the court's owner; the customer's name and
//  number (optional) are kept on the booking. The number gets the reminder
//  before the time (includes/reminders.php), like a Wagti customer's.
//  The same rules as a Wagti booking apply: inside the opening hours, not on
//  a closed hour, not in the past, on the hour or half hour.
//  Off until migrations/021_manual_bookings.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const CAME_BY = ['phone' => 'By phone', 'whatsapp' => 'By WhatsApp', 'door' => 'At the court'];

function manual_ready(mysqli $conn): bool {
    return schema_ready($conn, '021_manual_bookings.sql', ['bookings.guest_name']);
}

// Add it. Returns the new booking id, or an error message.
function manual_add(mysqli $conn, array $court, int $byUser, array $f): int|string {
    $name = trim($f['name'] ?? ''); $phone = trim($f['phone'] ?? ''); $via = $f['via'] ?? '';
    $date = $f['date'] ?? ''; $start = $f['start'] ?? ''; $end = $f['end'] ?? ''; $price = trim((string)($f['price'] ?? ''));
    if (!valid_name($name) || mb_strlen($name) > 80) return __('Please enter the customer\'s name (2 to 80 letters).');
    if ($phone !== '' && !valid_phone($phone)) return __('Phone number must look like 05XXXXXXXX, or leave it empty.');
    if (!isset(CAME_BY[$via])) return __('Please choose how the booking came.');
    if (($err = validate_slot($date, $start, $end)) !== '') return $err;
    $start = normalize_time($start);
    $end   = slot_end($start, $end);
    if ($price === '') {
        $price = slot_price($conn, $court, $date, $start, $end);
    } elseif (!is_numeric($price) || (float)$price < 0 || (float)$price > 100000) {
        return __('Please enter the price paid, in SAR (0 if it was free).');
    }
    $price = round((float)$price, 2);
    $courtId = (int)$court['court_id'];
    $owner = (int)($court['owner_id'] ?? 0) ?: $byUser;
    $phone = $phone === '' ? null : $phone;

    $conn->begin_transaction();
    try {
        $clash = slot_clash($conn, $courtId, $date, $start, $end, ['lock' => true]);
        if ($clash !== '') {
            $conn->rollback();
            return match ($clash) {
                'hours'  => hours_message(court_week($conn, $courtId), $date),
                'closed' => __('Part of this time is closed on the Close hours page. Open it again there first, then add the booking.'),
                default  => __('Someone has booked (or is paying for) part of this time already. Choose a free time.'),
            };
        }
        $ins = $conn->prepare("INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status, payment_id, guest_name, guest_phone, came_by)
                               VALUES (?, ?, ?, ?, ?, ?, 'confirmed', 'outside', ?, ?, ?)");
        $ins->bind_param("iisssdsss", $owner, $courtId, $date, $start, $end, $price, $name, $phone, $via);
        $ins->execute();
        $id = (int)$conn->insert_id;
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    audit('owner.manual_booking', ['booking' => $id, 'court' => $courtId, 'by' => $byUser, 'via' => $via, 'price' => $price]);
    return $id;
}

// The customer called it off (or it was added by mistake): the hour is free
// again. Nothing to refund: it was paid to the court.
function manual_cancel(mysqli $conn, int $bookingId, int $ownerId): bool {
    $u = $conn->prepare("UPDATE bookings b JOIN courts c ON c.court_id = b.court_id
                         SET b.status = 'cancelled', b.cancel_reason = 'customer', b.cancelled_at = NOW()
                         WHERE b.booking_id = ? AND b.payment_id = 'outside' AND b.status = 'confirmed'
                           AND TIMESTAMP(b.booking_date, b.end_time) > NOW() AND (c.owner_id = ? OR ? = 0)");
    $u->bind_param("iii", $bookingId, $ownerId, $ownerId);
    $u->execute();
    if (!$u->affected_rows) return false;
    audit('owner.manual_cancelled', ['booking' => $bookingId, 'by' => $ownerId ?: 'admin']);
    $q = $conn->prepare("SELECT court_id, booking_date FROM bookings WHERE booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (groups_ready($conn)) waitlist_sweep($conn, (int)$b['court_id'], $b['booking_date']);
    return true;
}

// Leaves out bookings an owner added for phone customers (their user_id is
// the owner's) and a company's weeks (on the Company page, paid on the
// invoice): they are not the user's own games to cancel or move.
function not_outside_sql(string $alias): string {
    return "COALESCE({$alias}.payment_id, '') NOT IN ('outside', 'invoice')";
}

// Upcoming bookings taken outside Wagti on one court.
function manual_upcoming(mysqli $conn, int $courtId): array {
    $q = $conn->prepare("SELECT booking_id, booking_date, start_time, end_time, total_price, guest_name, guest_phone, came_by FROM bookings
                         WHERE court_id = ? AND payment_id = 'outside' AND status = 'confirmed' AND TIMESTAMP(booking_date, end_time) > NOW()
                         ORDER BY booking_date, start_time");
    $q->bind_param("i", $courtId);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}

// "Paid outside Wagti · By WhatsApp", under the customer's name in lists.
function manual_tag_html(?string $via): string {
    return '<span class="tag-outside">' . e(__('Paid outside Wagti')) . (isset(CAME_BY[$via ?? '']) ? ' · ' . e(__(CAME_BY[$via])) : '') . '</span>';
}
