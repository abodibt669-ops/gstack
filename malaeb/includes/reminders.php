<?php
// ============================================================
//  includes/reminders.php — a text REMINDER_HOURS (2) before the time.
//
//  Sent once per booking, to whoever booked it, every friend who paid a share
//  of a group booking, the customer of a booking the owner took by phone or
//  WhatsApp (if the owner gave their number) and the coach booked with it.
//  Not for a booking made less than REMINDER_HOURS before its time, nor one
//  that is not confirmed. Sent by the timed jobs (tools/run_jobs.php) and,
//  with no schedule, whenever someone opens the home page or My Bookings.
//  SMS is simulated for now (includes/sms.php); My Bookings shows the same
//  "starts soon" line on the site.
//  Off until migrations/023_reminders.sql, or with REMINDER_HOURS = 0.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function reminders_ready(mysqli $conn): bool {
    return REMINDER_HOURS > 0 && schema_ready($conn, '023_reminders.sql', ['bookings.reminded_at']);
}

// Send the reminders that are due. Returns how many bookings were reminded.
function reminders_send(mysqli $conn, ?DateTimeImmutable $now = null): int {
    if (!reminders_ready($conn)) return 0;
    $now ??= new DateTimeImmutable();
    $until = $now->modify('+' . REMINDER_HOURS . ' hours')->format('Y-m-d H:i:s');
    $nowS  = $now->format('Y-m-d H:i:s');
    $h = REMINDER_HOURS;
    $q = $conn->prepare("SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.payment_id, c.name AS court, u.phone
                         FROM bookings b JOIN courts c ON c.court_id = b.court_id JOIN users u ON u.user_id = b.user_id
                         WHERE b.status = 'confirmed' AND b.reminded_at IS NULL
                           AND TIMESTAMP(b.booking_date, b.start_time) > ? AND TIMESTAMP(b.booking_date, b.start_time) <= ?
                           AND b.created_at <= TIMESTAMP(b.booking_date, b.start_time) - INTERVAL ? HOUR
                         LIMIT 200");
    $q->bind_param("ssi", $nowS, $until, $h);
    $q->execute();
    $sent = 0;
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
        $id = (int)$b['booking_id'];
        // Claimed first, so two jobs running at once remind once.
        $m = $conn->prepare("UPDATE bookings SET reminded_at = NOW() WHERE booking_id = ? AND reminded_at IS NULL");
        $m->bind_param("i", $id);
        $m->execute();
        if (!$m->affected_rows) continue;
        $phones = reminder_phones($conn, $b);
        $vars = ['court' => $b['court'], 'time' => time_range($b['start_time'], $b['end_time']), 'date' => $b['booking_date']];
        $text = in_both_langs(fn() => __('Wagti reminder: :court, :date, :time. See you there!', $vars));
        foreach ($phones as $p) sms_notify($p, $text);
        audit('booking.reminded', ['booking' => $id, 'to' => count($phones)]);
        $sent++;
    }
    return $sent;
}

// Who gets the reminder of one booking: numbers, each once.
function reminder_phones(mysqli $conn, array $b): array {
    $id = (int)$b['booking_id'];
    $phones = [];
    if ($b['payment_id'] === 'outside') {
        $g = $conn->prepare("SELECT guest_phone FROM bookings WHERE booking_id = ?");
        $g->bind_param("i", $id);
        $g->execute();
        $phones[] = (string)($g->get_result()->fetch_assoc()['guest_phone'] ?? '');
    } else {
        $phones[] = (string)$b['phone'];
    }
    if (groups_ready($conn) && ($grp = group_find($conn, 'booking', $id))) {
        $p = $conn->prepare("SELECT DISTINCT u.phone FROM group_shares s JOIN users u ON u.user_id = s.user_id WHERE s.group_id = ? AND s.status = 'paid'");
        $p->bind_param("i", $grp['group_id']);
        $p->execute();
        $phones = array_merge($phones, array_column($p->get_result()->fetch_all(MYSQLI_ASSOC), 'phone'));
    }
    if (function_exists('coach_for_booking') && ($c = coach_for_booking($conn, $id))) $phones[] = (string)$c['phone'];
    return array_values(array_unique(array_filter(array_map('strval', $phones))));
}

// "Starts in under 2 hours", for My Bookings. '' otherwise.
function starts_soon_html(string $date, string $start, ?DateTimeImmutable $now = null): string {
    if (REMINDER_HOURS <= 0) return '';
    $now ??= new DateTimeImmutable();
    $at = slot_at($date, $start);
    if ($at <= $now || $at > $now->modify('+' . REMINDER_HOURS . ' hours')) return '';
    return '<span class="starts-soon">' . e(__('Starts in under :hours hours', ['hours' => REMINDER_HOURS])) . '</span>';
}
