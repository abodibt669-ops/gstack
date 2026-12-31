<?php
// ============================================================
//  includes/coaches.php — a coach with the court.
//
//  A coach signs up on coach.php (sports, fee per hour, district, a line
//  about them); the admin approves them on admin/approvals.php before they
//  appear. On the booking page a player then picks a coach who teaches that
//  sport, and books the court and the coach together:
//    - the coach's fee (per hour, between COACH_FEE_MIN and COACH_FEE_MAX)
//      is added to the price: of the booking, of every week, of the group's
//      total. It is paid in the same checkout; the court's earnings leave it
//      out (booking_coaches.fee);
//    - a coach can't be booked twice at once, on any court;
//    - a move keeps the coach, if the coach is free at the new time;
//    - the refund rules are the booking's: the fee comes back with it;
//    - the coach gets a text when the booking is paid and the reminder
//      before the time (includes/reminders.php), and sees the sessions on
//      coach.php. A coach can pause (not offered) and come back.
//  Off until migrations/027_coaches.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const COACH_STATUSES = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Not approved', 'paused' => 'Paused'];

function coaches_ready(mysqli $conn): bool {
    return schema_ready($conn, '027_coaches.sql', ['coaches', 'booking_coaches']);
}

function coach_of_user(mysqli $conn, int $userId): ?array {
    if (!coaches_ready($conn)) return null;
    $q = $conn->prepare("SELECT * FROM coaches WHERE user_id = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

// Sign up, or change the details. A new or rejected coach waits for approval;
// an approved one stays approved. '' or why not.
function coach_save(mysqli $conn, int $userId, array $f): string {
    $sports = array_values(array_intersect(SPORTS, (array)($f['sports'] ?? [])));
    $fee = trim((string)($f['fee'] ?? '')); $district = (string)($f['district'] ?? ''); $bio = trim((string)($f['bio'] ?? ''));
    if (!$sports) return __('Choose at least one sport you coach.');
    if (!is_numeric($fee) || (float)$fee < COACH_FEE_MIN || (float)$fee > COACH_FEE_MAX)
        return __('The fee per hour must be between :min and :max SAR.', ['min' => COACH_FEE_MIN, 'max' => COACH_FEE_MAX]);
    if ($district !== '' && !isset(DISTRICTS[$district])) return __('Please choose a district from the list.');
    if (mb_strlen($bio) > 200) return __('The line about you can be at most 200 characters.');
    $set = implode(',', $sports); $fee = round((float)$fee, 2); $district = $district === '' ? null : $district;
    $q = $conn->prepare("INSERT INTO coaches (user_id, sports, fee_per_hour, district, bio) VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE sports = VALUES(sports), fee_per_hour = VALUES(fee_per_hour), district = VALUES(district), bio = VALUES(bio),
                                                 status = IF(status = 'rejected', 'pending', status)");
    $q->bind_param("isdss", $userId, $set, $fee, $district, $bio);
    $q->execute();
    audit('coach.saved', ['user' => $userId, 'fee' => $fee]);
    return '';
}

// Pause (not offered on the booking page) or come back.
function coach_pause(mysqli $conn, int $userId, bool $pause): bool {
    $q = $conn->prepare($pause ? "UPDATE coaches SET status = 'paused' WHERE user_id = ? AND status = 'approved'"
                               : "UPDATE coaches SET status = 'approved' WHERE user_id = ? AND status = 'paused'");
    $q->bind_param("i", $userId);
    $q->execute();
    return $q->affected_rows > 0;
}

// The admin's decision.
function coach_review(mysqli $conn, int $coachId, int $adminId, string $status): bool {
    if (!in_array($status, ['approved', 'rejected'], true)) return false;
    $q = $conn->prepare("UPDATE coaches SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE coach_id = ?");
    $q->bind_param("sii", $status, $adminId, $coachId);
    $q->execute();
    if (!$q->affected_rows) return false;
    audit('coach.' . $status, ['coach' => $coachId]);
    if ($status === 'approved' && ($c = coach_find($conn, $coachId))) {
        sms_notify((string)$c['phone'], in_both_langs(fn() => __('Wagti: you are approved as a coach. Players can now book you with a court.')));
    }
    return true;
}

function coach_find(mysqli $conn, int $coachId, bool $approvedOnly = false): ?array {
    if (!coaches_ready($conn)) return null;
    $only = $approvedOnly ? "AND k.status = 'approved'" : '';      // one of two fixed strings
    $q = $conn->prepare("SELECT k.*, u.full_name, u.phone FROM coaches k JOIN users u ON u.user_id = k.user_id WHERE k.coach_id = ? {$only}");
    $q->bind_param("i", $coachId);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

// Approved coaches of a sport, the ones near the court's district first.
function coaches_for_sport(mysqli $conn, string $sport, ?string $district = null): array {
    if (!coaches_ready($conn)) return [];
    $q = $conn->prepare("SELECT k.coach_id, k.fee_per_hour, k.district, k.bio, u.full_name FROM coaches k JOIN users u ON u.user_id = k.user_id
                         WHERE k.status = 'approved' AND FIND_IN_SET(?, k.sports) ORDER BY k.fee_per_hour, u.full_name");
    $q->bind_param("s", $sport);
    $q->execute();
    $all = $q->get_result()->fetch_all(MYSQLI_ASSOC);
    if ($district) usort($all, fn($a, $b) => (district_km($district, $a['district']) ?? 999) <=> (district_km($district, $b['district']) ?? 999));
    return $all;
}

// The fee for a booking of $start..$end with this coach.
function coach_fee(array $coach, string $start, string $end): float {
    return round((float)$coach['fee_per_hour'] * slot_hours($start, $end), 2);
}

// Is the coach booked (or held while someone pays) at that time, anywhere?
function coach_busy(mysqli $conn, int $coachId, string $date, string $start, string $end, int $exceptBooking = 0): bool {
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM booking_coaches bc JOIN bookings b ON b.booking_id = bc.booking_id
                         WHERE bc.coach_id = ? AND b.booking_id <> ? AND " . slot_busy('b') . " AND " . slot_overlap_sql('b'));
    $bind = slot_overlap_binds($date, $start, $end);
    $q->bind_param("iissss", $coachId, $exceptBooking, ...$bind);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'] > 0;
}

function coach_attach(mysqli $conn, int $bookingId, int $coachId, float $fee): void {
    $q = $conn->prepare("INSERT INTO booking_coaches (booking_id, coach_id, fee) VALUES (?, ?, ?)");
    $q->bind_param("iid", $bookingId, $coachId, $fee);
    $q->execute();
}

// The coach booked with a booking (name, phone, fee), or null.
function coach_for_booking(mysqli $conn, int $bookingId): ?array {
    if (!coaches_ready($conn)) return null;
    $q = $conn->prepare("SELECT bc.coach_id, bc.fee, u.full_name, u.phone FROM booking_coaches bc
                         JOIN coaches k ON k.coach_id = bc.coach_id JOIN users u ON u.user_id = k.user_id WHERE bc.booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

// "Coach: Name", for the lists. '' without one.
function coach_line_html(mysqli $conn, int $bookingId): string {
    $c = coach_for_booking($conn, $bookingId);
    return $c ? '<span class="extras-line coach-line">' . e(__('Coach: :name', ['name' => $c['full_name']])) . '</span>' : '';
}

// The booking was paid: tell the coach.
function coach_tell_booked(mysqli $conn, int $bookingId): void {
    $c = coach_for_booking($conn, $bookingId);
    if (!$c) return;
    $q = $conn->prepare("SELECT b.booking_date, b.start_time, b.end_time, ct.name FROM bookings b JOIN courts ct ON ct.court_id = b.court_id WHERE b.booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    $vars = ['court' => $b['name'], 'date' => $b['booking_date'], 'time' => time_range($b['start_time'], $b['end_time'])];
    sms_notify((string)$c['phone'], in_both_langs(fn() => __('Wagti: you are booked to coach at :court, :date, :time.', $vars)));
}

// A coach's sessions to come (paid or being paid).
function coach_sessions(mysqli $conn, int $coachId): array {
    $q = $conn->prepare("SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.status, bc.fee, c.name AS court, u.full_name AS player
                         FROM booking_coaches bc JOIN bookings b ON b.booking_id = bc.booking_id
                         JOIN courts c ON c.court_id = b.court_id JOIN users u ON u.user_id = b.user_id
                         WHERE bc.coach_id = ? AND " . slot_busy('b') . " AND TIMESTAMP(b.booking_date, b.end_time) > NOW()
                         ORDER BY b.booking_date, b.start_time");
    $q->bind_param("i", $coachId);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}

// The coach select for the booking form. '' when no coach teaches the sport.
function coach_field_html(array $coaches, int $picked = 0): string {
    if (!$coaches) return '';
    $opts = '<option value="0" data-fee="0">' . e(__('No coach')) . '</option>';
    foreach ($coaches as $c) {
        $opts .= '<option value="' . (int)$c['coach_id'] . '" data-fee="' . e((float)$c['fee_per_hour']) . '"' . ($picked === (int)$c['coach_id'] ? ' selected' : '') . '>'
               . e($c['full_name']) . ' · ' . e(number_format((float)$c['fee_per_hour'], 0)) . ' ' . e(__('SAR/hr'))
               . ($c['district'] ? ' · ' . e(__($c['district'])) : '') . '</option>';
    }
    return '<label for="coach_id">' . e(__('Coach (optional)')) . '</label><select id="coach_id" name="coach_id" data-coach>' . $opts . '</select>'
         . '<p class="form-hint form-hint-start">' . e(__('The coach\'s fee per hour is added to the price. Coaches are checked by Wagti.')) . '</p>';
}
