<?php
// ============================================================
//  includes/storms.php — dust storm: move the booking for free.
//
//  The owner marks a dust storm on their courts (an admin can mark it on
//  every court at once) for a time on a date: owner/storm.php. Everyone with
//  a booking in that time gets a text, and the booking can be moved for free:
//    - it does not use the one free move (FREE_MOVES) and works after the
//      usual move deadline (MOVE_UNTIL_HOURS), until the time starts;
//    - to any free time inside the opening hours, up to STORM_MOVE_DAYS days
//      after the booking's date;
//    - keeping the price paid (the court carries any difference:
//      STORM_MOVE_PRICE_GAP_PAID_BY).
//  A group booking can't be moved (everyone paid for that time); its players
//  are told the court can call it off for the weather, which refunds everyone
//  in full (includes/refunds.php). Bookings taken by phone are the owner's to
//  rearrange. Removing a storm stops new free moves; what was moved stays.
//  Off until migrations/024_dust_storms.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function storms_ready(mysqli $conn): bool {
    return schema_ready($conn, '024_dust_storms.sql', ['dust_storms']);
}

// Mark a storm on $courtIds (null: every court, admins only). Returns
// [storm ids, how many players were told] or an error message.
function storm_add(mysqli $conn, ?array $courtIds, int $byUser, string $date, string $start, string $end): array|string {
    $why = validate_closure($date, $start, $end);
    if ($why !== '') return $why;
    if ($courtIds !== null && !$courtIds) return __('Choose at least one court.');
    $start = normalize_time($start); $end = slot_end($start, $end);
    $ids = [];
    $ins = $conn->prepare("INSERT INTO dust_storms (court_id, storm_date, start_time, end_time, created_by) VALUES (?, ?, ?, ?, ?)");
    foreach ($courtIds ?? [null] as $cid) {
        $ins->bind_param("isssi", $cid, $date, $start, $end, $byUser);
        $ins->execute();
        $ids[] = (int)$conn->insert_id;
    }
    audit('storm.marked', ['storms' => $ids, 'courts' => $courtIds ?? 'all', 'date' => $date, 'from' => $start, 'to' => $end, 'by' => $byUser]);
    return [$ids, storm_tell($conn, $courtIds, $date, $start, $end)];
}

// Text everyone booked in the storm. Returns how many numbers were told.
function storm_tell(mysqli $conn, ?array $courtIds, string $date, string $start, string $end): int {
    $courts = $courtIds === null ? '' : ' AND b.court_id IN (' . implode(',', array_map('intval', $courtIds)) . ')';   // integers only
    $when = slot_overlap_sql('b') . $courts;        // fixed SQL and integers only
    $q = $conn->prepare("SELECT b.booking_id, b.booking_date, b.start_time, c.name AS court, u.phone FROM bookings b
                         JOIN courts c ON c.court_id = b.court_id JOIN users u ON u.user_id = b.user_id
                         WHERE b.status = 'confirmed' AND COALESCE(b.payment_id, '') NOT IN ('outside', 'tournament')
                           AND TIMESTAMP(b.booking_date, b.start_time) > NOW() AND {$when}");
    $bind = slot_overlap_binds($date, $start, $end);
    $q->bind_param("ssss", ...$bind);
    $q->execute();
    $told = 0;
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $b) {
        $vars = ['court' => $b['court'], 'when' => $b['booking_date'] . ' ' . clock($b['start_time']), 'days' => STORM_MOVE_DAYS];
        $grp = groups_ready($conn) ? group_find($conn, 'booking', (int)$b['booking_id']) : null;
        $phones = [(string)$b['phone']];
        if ($grp) {
            $p = $conn->prepare("SELECT DISTINCT u.phone FROM group_shares s JOIN users u ON u.user_id = s.user_id WHERE s.group_id = ? AND s.status = 'paid'");
            $p->bind_param("i", $grp['group_id']);
            $p->execute();
            $phones = array_merge($phones, array_column($p->get_result()->fetch_all(MYSQLI_ASSOC), 'phone'));
        }
        $text = in_both_langs(fn() => $grp
            ? __('Wagti: a dust storm is expected at :court on :when. If play is called off for the weather, everyone gets a full refund.', $vars)
            : __('Wagti: a dust storm is expected at :court on :when. You can move your booking for free (within :days days) on My Bookings.', $vars));
        foreach (array_unique(array_filter($phones)) as $ph) { if (sms_notify((string)$ph, $text)) $told++; }
    }
    return $told;
}

// The storm a booking's time falls in, or null.
function storm_for(mysqli $conn, int $courtId, string $date, string $start, string $end): ?array {
    if (!storms_ready($conn)) return null;
    $q = $conn->prepare("SELECT storm_id, storm_date, start_time, end_time FROM dust_storms
                         WHERE removed_at IS NULL AND (court_id = ? OR court_id IS NULL) AND " . slot_overlap_sql('', 'storm_date') . " LIMIT 1");
    $bind = slot_overlap_binds($date, $start, $end);
    $q->bind_param("issss", $courtId, ...$bind);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

// Can this booking be moved for free because of a storm? (Not a group, not
// a phone booking, its time not started.)
function storm_move_ok(mysqli $conn, array $b, bool $group = false): bool {
    if ($group || in_array((string)($b['payment_id'] ?? ''), ['outside', 'tournament'], true)) return false;
    if (slot_at($b['booking_date'], $b['start_time']) <= new DateTimeImmutable()) return false;
    return storm_for($conn, (int)$b['court_id'], $b['booking_date'], $b['start_time'], $b['end_time']) !== null;
}

// The last date a storm move can go to.
function storm_last_date(string $bookingDate): string {
    return (new DateTimeImmutable($bookingDate))->modify('+' . STORM_MOVE_DAYS . ' days')->format('Y-m-d');
}

// Storms not over yet, on these courts (null: all), soonest first.
function storms_upcoming(mysqli $conn, ?array $courtIds): array {
    if (!storms_ready($conn)) return [];
    $courts = $courtIds === null ? '' : ' AND (s.court_id IS NULL OR s.court_id IN (' . (implode(',', array_map('intval', $courtIds)) ?: '0') . '))';  // integers only
    $r = $conn->query("SELECT s.storm_id, s.court_id, s.storm_date, s.start_time, s.end_time, c.name AS court FROM dust_storms s
                       LEFT JOIN courts c ON c.court_id = s.court_id
                       WHERE s.removed_at IS NULL AND TIMESTAMP(s.storm_date, s.end_time) > NOW() {$courts}
                       ORDER BY s.storm_date, s.start_time");
    return $r->fetch_all(MYSQLI_ASSOC);
}

// Remove a storm: no more free moves for it. An owner removes only their own
// courts' storms; an admin ($ownerId 0) any.
function storm_remove(mysqli $conn, int $stormId, int $ownerId): bool {
    $u = $conn->prepare("UPDATE dust_storms s LEFT JOIN courts c ON c.court_id = s.court_id SET s.removed_at = NOW()
                         WHERE s.storm_id = ? AND s.removed_at IS NULL AND (? = 0 OR (s.court_id IS NOT NULL AND c.owner_id = ?))");
    $u->bind_param("iii", $stormId, $ownerId, $ownerId);
    $u->execute();
    if ($u->affected_rows) audit('storm.removed', ['storm' => $stormId, 'by' => $ownerId ?: 'admin']);
    return $u->affected_rows > 0;
}
