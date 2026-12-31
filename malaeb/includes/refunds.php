<?php
// ============================================================
//  includes/refunds.php — the refund policy.
//
//    Cancel REFUND_FULL_HOURS (24) or more before the time: full refund.
//    Cancel later: refunded once, after the time has passed: all of it if
//      someone else booked the time, REFUND_LATE_PERCENT (half) if not
//      (REFUND_LATE_ONCE; with it off: half at once, the rest when rebooked).
//      If others booked only part of the time, the rest of the court price
//      comes back for that part.
//    One free move instead of cancelling (FREE_MOVES), up to
//      MOVE_UNTIL_HOURS (6) before the time.
//    The court cancels: full refund, plus COURT_CANCEL_CREDIT_PERCENT (10%)
//      off the customer's next booking, usable for COURT_CREDIT_DAYS (90).
//    Extras picked with a booking (includes/extras.php) always come back in
//      full: the time rule is about the court's time only.
//    Weather or a fault stops play: full refund.
//
//  How it applies:
//    A booking paid in one go       its payment is refunded by the rule.
//    A group booking                each share is its own payment and is
//                                   refunded on its own, by the same rule,
//                                   to whoever paid it. Only the organiser can
//                                   cancel a group booking, and the rule then
//                                   applies to every share alike. A group that
//                                   was never filled or paid in time, a share
//                                   paid after its place had gone: full refund.
//    A weekly booking               each week is a booking with its own price
//                                   and date: cancelling one week refunds that
//                                   week's part of the series payment by the
//                                   rule; "Stop weekly" does that for each week
//                                   to come (weeks 24h+ away in full). Each
//                                   week has its own free move.
//    A tournament                   the court cancelling it refunds every
//                                   team's fee in full, plus 10% off the
//                                   captain's next booking.
//
//  Points (player_points) that paid part of a share are not money and are not
//  refunded as money; the 10% credit is taken off the price before payment,
//  so a refund is always of what was actually paid.
//
//  Every refund is one row in `refunds` and one call to the gateway. A late
//  cancel waits as a 'pending' row until the time has passed, so a booking's
//  payment is refunded once. The one payment of a weekly booking still gets a
//  refund per week cancelled; whether Moyasar accepts more than one partial
//  refund on a payment is not confirmed (see SERVER_SETUP.md).
//  Off until migrations/011_refunds.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// payment_id values that are not a Wagti payment, so nothing is refunded
// through the gateway: a group's shares are paid one by one, a tournament's
// court time by the teams' fees, a booking taken by phone or WhatsApp was paid
// to the court ('outside', includes/manual.php), and a company's weeks are paid
// on its monthly invoice ('invoice', includes/companies.php).
const NOT_PAID_HERE = ['group', 'tournament', 'outside', 'invoice'];

function refunds_ready(mysqli $conn): bool {
    return schema_ready($conn, '011_refunds.sql', ['refunds', 'booking_credits', 'bookings.moves_used', 'bookings.cancel_reason']);
}

// ---------------------------------------------------------------
//  Pure rules. tests/feature_tests.php covers these.
// ---------------------------------------------------------------

// What a customer cancelling now gets back of $paid: [halalas, 'early'|'late'].
// $extras (part of $paid) always comes back in full. For a late cancel this is
// what comes back if nobody else books the time.
function refund_for_cancel(int $paid, DateTimeImmutable $now, DateTimeImmutable $start, int $extras = 0): array {
    $hours = ($start->getTimestamp() - $now->getTimestamp()) / 3600;
    $extras = min($extras, $paid);
    return $hours >= REFUND_FULL_HOURS ? [$paid, 'early'] : [$extras + intdiv(($paid - $extras) * REFUND_LATE_PERCENT, 100), 'late'];
}

// A late cancel, worked out after the time: the extras, the late percentage of
// the court price, and the rest of the court price for the part of the time
// someone else booked ($covered of $steps half hours). All booked: everything.
function late_refund_amount(int $paid, int $extras, int $covered, int $steps): int {
    $extras = min($extras, $paid);
    $court  = $paid - $extras;
    $base   = intdiv($court * REFUND_LATE_PERCENT, 100);
    if ($steps <= 0) return $extras + $base;
    return $extras + $base + intdiv(($court - $base) * max(0, min($covered, $steps)), $steps);
}

// Can this booking still be moved for free?
function can_move(int $movesUsed, DateTimeImmutable $now, DateTimeImmutable $start): bool {
    return $movesUsed < FREE_MOVES && ($start->getTimestamp() - $now->getTimestamp()) >= MOVE_UNTIL_HOURS * 3600;
}

function refund_deadlines(DateTimeImmutable $start): array {
    return [$start->modify('-' . REFUND_FULL_HOURS . ' hours'), $start->modify('-' . MOVE_UNTIL_HOURS . ' hours')];
}

// ---------------------------------------------------------------
//  The gateway
// ---------------------------------------------------------------

// Refund $halalas of a payment. Simulate mode records it; live mode asks
// Moyasar (POST /payments/{id}/refund with the amount in halalas).
function gateway_refund(string $paymentId, int $halalas): array {
    if (PAYMENTS_MODE !== 'live') {
        return ['ok' => true, 'ref' => 'sim_refund_' . bin2hex(random_bytes(6))];
    }
    $res = moyasar_request('POST', '/payments/' . rawurlencode($paymentId) . '/refund', ['amount' => $halalas]);
    return ['ok' => (bool)($res['_ok'] ?? false), 'ref' => (string)($res['id'] ?? '')];
}

// One refund, once. Returns the halalas refunded (0 if nothing was due, or it
// had already been made).
function refund_issue(mysqli $conn, int $userId, string $paymentId, int $halalas, string $reason, array $ref = []): int {
    if ($halalas <= 0 || $paymentId === '' || in_array($paymentId, NOT_PAID_HERE, true)) return 0;
    $b = (int)($ref['booking'] ?? 0); $s = (int)($ref['share'] ?? 0); $t = (int)($ref['team'] ?? 0);
    $ins = $conn->prepare("INSERT IGNORE INTO refunds (user_id, payment_id, amount_halalas, reason, booking_id, share_id, team_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $ins->bind_param("isisiii", $userId, $paymentId, $halalas, $reason, $b, $s, $t);
    $ins->execute();
    if (!$ins->affected_rows) return 0;
    $id = (int)$conn->insert_id;
    $g = gateway_refund($paymentId, $halalas);
    $st = $g['ok'] ? 'done' : 'failed';
    $u = $conn->prepare("UPDATE refunds SET status = ?, gateway_ref = ?, done_at = IF(? = 'done', NOW(), NULL) WHERE refund_id = ?");
    $u->bind_param("sssi", $st, $g['ref'], $st, $id);
    $u->execute();
    audit($g['ok'] ? 'refund.made' : 'refund.failed', ['refund' => $id, 'payment' => $paymentId, 'amount' => $halalas, 'reason' => $reason] + $ref);
    return $g['ok'] ? $halalas : 0;
}

// ---------------------------------------------------------------
//  What was paid for a booking, part by part
// ---------------------------------------------------------------

// [['user' => id, 'payment' => id, 'paid' => halalas, 'share' => id], ...]:
// each payment behind this booking and how much of it is this booking's.
function booking_paid_parts(mysqli $conn, int $bookingId): array {
    $q = $conn->prepare("SELECT booking_id, user_id, total_price, payment_id, " . series_col('bookings') . " AS series_id FROM bookings WHERE booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (!$b) return [];
    if (groups_ready($conn) && ($g = group_find($conn, 'booking', $bookingId))) {
        $s = $conn->prepare("SELECT share_id, user_id, payment_id, amount_halalas FROM group_shares WHERE group_id = ? AND status = 'paid'");
        $s->bind_param("i", $g['group_id']);
        $s->execute();
        $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        // Extras are split with the price: each share carries its part.
        $xh = booking_extras_halalas($conn, $bookingId);
        $th = payment_amount_halalas($b['total_price']);
        $out = [];
        foreach ($rows as $r) {
            $paid = share_paid_halalas($conn, (int)$r['share_id']);
            $out[] = ['user' => (int)$r['user_id'], 'payment' => (string)$r['payment_id'], 'paid' => $paid, 'share' => (int)$r['share_id'],
                      'extras' => $th > 0 ? min($paid, intdiv($xh * (int)$r['amount_halalas'], $th)) : 0];
        }
        return $out;
    }
    $price = payment_amount_halalas($b['total_price']);
    if ($price <= 0 || $b['payment_id'] === null || in_array((string)$b['payment_id'], ['', ...NOT_PAID_HERE], true)) return [];
    if ($b['series_id']) {
        // A week's part of the series payment, less its part of any credit.
        $t = $conn->prepare("SELECT total_price FROM booking_series WHERE series_id = ?");
        $t->bind_param("i", $b['series_id']);
        $t->execute();
        $seriesTotal = payment_amount_halalas($t->get_result()->fetch_assoc()['total_price'] ?? 0);
        $credit = credit_amount($conn, 'series', (int)$b['series_id']);
        $paid = $price - ($seriesTotal > 0 ? intdiv($credit * $price, $seriesTotal) : 0);
    } else {
        $paid = $price - credit_amount($conn, 'booking', $bookingId);
    }
    $paid = max(0, $paid);
    return [['user' => (int)$b['user_id'], 'payment' => (string)$b['payment_id'], 'paid' => $paid, 'share' => 0,
             'extras' => min($paid, booking_extras_halalas($conn, $bookingId))]];
}

// What cancelling this booking now would give back, in total (for the
// button): [halalas, 'early'|'late', everything paid].
function refund_preview(mysqli $conn, int $bookingId, string $date, string $start): array {
    [$total, $kind, $all] = [0, 'early', 0];
    foreach (booking_paid_parts($conn, $bookingId) as $p) {
        [$amount, $kind] = refund_for_cancel($p['paid'], new DateTimeImmutable(), new DateTimeImmutable("{$date} {$start}"), $p['extras']);
        $total += $amount;
        $all   += $p['paid'];
    }
    return [$total, $kind, $all];
}

// The booking has just been cancelled (its status is already 'cancelled').
// $why: customer (the time rule), court (full + credit), weather / fault
// (full), unfilled (never filled or paid in time: full). Returns halalas
// refunded in all.
function cancel_refunds(mysqli $conn, int $bookingId, string $why): int {
    if (!refunds_ready($conn)) return 0;
    $q = $conn->prepare("SELECT booking_date, start_time FROM bookings WHERE booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (!$b) return 0;
    $m = $conn->prepare("UPDATE bookings SET cancelled_at = NOW(), cancel_reason = ? WHERE booking_id = ? AND cancel_reason IS NULL");
    $m->bind_param("si", $why, $bookingId);
    $m->execute();
    $start = new DateTimeImmutable($b['booking_date'] . ' ' . $b['start_time']);
    $done = 0;
    foreach (booking_paid_parts($conn, $bookingId) as $p) {
        [$amount, $reason] = $why === 'customer'
            ? refund_for_cancel($p['paid'], new DateTimeImmutable(), $start, $p['extras'])
            : [$p['paid'], $why === 'unfilled' ? 'no_place' : $why];
        if ($reason === 'late' && REFUND_LATE_ONCE) {
            // Nothing yet: refunded once, after the time (refunds_settle()).
            refund_hold($conn, $p['user'], $p['payment'], $amount, ['booking' => $bookingId, 'share' => $p['share']]);
            continue;
        }
        $done += refund_issue($conn, $p['user'], $p['payment'], $amount, $reason, ['booking' => $bookingId, 'share' => $p['share']]);
        if ($p['share'] && $reason !== 'late') points_return($conn, $p['share']);
        if ($why === 'court') credit_give($conn, $p['user'], $bookingId);
    }
    return $done;
}

// A payment that came in for a place that had already gone: all of it back
// (and any points that paid part of a share).
function refund_no_place(mysqli $conn, int $userId, string $paymentId, int $halalas, array $ref): int {
    if (!refunds_ready($conn)) return 0;
    $done = refund_issue($conn, $userId, $paymentId, $halalas, 'no_place', $ref);
    if (!empty($ref['share'])) points_return($conn, (int)$ref['share']);
    return $done;
}

// A late cancel's refund, waiting for the time to pass: a 'pending' row with
// what comes back if nobody else books the time.
function refund_hold(mysqli $conn, int $userId, string $paymentId, int $halalas, array $ref): void {
    if ($paymentId === '' || in_array($paymentId, NOT_PAID_HERE, true)) return;
    $b = (int)($ref['booking'] ?? 0); $s = (int)($ref['share'] ?? 0);
    $ins = $conn->prepare("INSERT IGNORE INTO refunds (user_id, payment_id, amount_halalas, reason, booking_id, share_id, status) VALUES (?, ?, ?, 'late', ?, ?, 'pending')");
    $ins->bind_param("isiii", $userId, $paymentId, $halalas, $b, $s);
    $ins->execute();
    if ($ins->affected_rows) audit('refund.waiting', ['payment' => $paymentId, 'if_not_rebooked' => $halalas] + $ref);
}

// How much of a booking's time someone else booked: [half hours booked by
// others, half hours in all]. "Someone else": not the person who cancelled,
// and a booking they do not play in.
function slot_cover(mysqli $conn, int $bookingId, int $userId): array {
    $q = $conn->prepare("SELECT court_id, booking_date, start_time, end_time FROM bookings WHERE booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (!$b) return [0, 0];
    // Across midnight too: minutes are counted from the start of this booking's date.
    $o = $conn->prepare("SELECT booking_id, user_id, DATEDIFF(booking_date, ?) AS days, start_time, end_time FROM bookings
                         WHERE court_id = ? AND " . slot_overlap_sql() . " AND status = 'confirmed' AND booking_id <> ?");
    $binds = slot_overlap_binds($b['booking_date'], $b['start_time'], $b['end_time']);
    $o->bind_param("sissssi", $b['booking_date'], $b['court_id'], ...[...$binds, $bookingId]);
    $o->execute();
    $others = [];
    foreach ($o->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if ((int)$r['user_id'] === $userId) continue;
        if (function_exists('players_ready') && players_ready($conn) && in_array($userId, booking_players($conn, (int)$r['booking_id']), true)) continue;
        $shift = (int)$r['days'] * 1440;
        $others[] = [slot_minutes($r['start_time']) + $shift, slot_minutes($r['end_time']) + $shift];
    }
    [$from, $to] = [slot_minutes($b['start_time']), slot_minutes($b['end_time'])];
    $steps = 0; $covered = 0;
    for ($m = $from; $m < $to; $m += 30) {
        $steps++;
        foreach ($others as [$a, $z]) if ($a <= $m && $m + 30 <= $z) { $covered++; break; }
    }
    return [$covered, $steps];
}

// Late cancels whose time has passed: each refunded now, once. Cheap enough
// for the pages that show bookings, and tools/run_jobs.php runs it too.
function refunds_settle(mysqli $conn): int {
    if (!refunds_ready($conn)) return 0;
    $due = $conn->query(
        "SELECT r.refund_id, r.user_id, r.payment_id, r.booking_id, r.share_id, r.amount_halalas
         FROM refunds r JOIN bookings b ON b.booking_id = r.booking_id
         WHERE r.status = 'pending' AND r.reason = 'late' AND r.gateway_ref IS NULL
           AND TIMESTAMP(b.booking_date, b.end_time) <= NOW()
         LIMIT 50"
    )->fetch_all(MYSQLI_ASSOC);
    $done = 0;
    foreach ($due as $r) {
        $part = null;
        foreach (booking_paid_parts($conn, (int)$r['booking_id']) as $p) {
            if ($p['payment'] === $r['payment_id'] && $p['share'] === (int)$r['share_id']) $part = $p;
        }
        [$covered, $steps] = slot_cover($conn, (int)$r['booking_id'], (int)$r['user_id']);
        $amount = $part ? late_refund_amount($part['paid'], $part['extras'], $covered, $steps) : (int)$r['amount_halalas'];
        $reason = $steps > 0 && $covered === $steps ? 'rebooked' : 'late';
        // Claim it first, so two requests at once never refund it twice.
        $c = $conn->prepare("UPDATE refunds SET gateway_ref = 'settling', amount_halalas = ? WHERE refund_id = ? AND status = 'pending' AND gateway_ref IS NULL");
        $c->bind_param("ii", $amount, $r['refund_id']);
        $c->execute();
        if (!$c->affected_rows) continue;
        if ($reason === 'rebooked') {
            try {
                $rn = $conn->prepare("UPDATE refunds SET reason = 'rebooked' WHERE refund_id = ?");
                $rn->bind_param("i", $r['refund_id']);
                $rn->execute();
            } catch (mysqli_sql_exception $e) {
                $reason = 'late';                 // a 'rebooked' row already exists for it (an older two-step refund)
            }
        }
        $g = $amount > 0 ? gateway_refund((string)$r['payment_id'], $amount) : ['ok' => true, 'ref' => ''];
        $st = $g['ok'] ? 'done' : 'failed';
        $u = $conn->prepare("UPDATE refunds SET status = ?, gateway_ref = ?, done_at = IF(? = 'done', NOW(), NULL) WHERE refund_id = ?");
        $u->bind_param("sssi", $st, $g['ref'], $st, $r['refund_id']);
        $u->execute();
        audit($g['ok'] ? 'refund.made' : 'refund.failed', ['refund' => (int)$r['refund_id'], 'payment' => $r['payment_id'], 'amount' => $amount,
              'reason' => $reason, 'booked_by_others' => "{$covered}/{$steps}", 'booking' => (int)$r['booking_id'], 'share' => (int)$r['share_id']]);
        if ($g['ok']) {
            $done += $amount;
            if ((int)$r['share_id'] && $reason === 'rebooked') points_return($conn, (int)$r['share_id']);
            refund_tell($conn, (int)$r['user_id'], (int)$r['booking_id'], $amount);
        }
    }
    return $done;
}

// A text: the refund for a late cancel has been made.
function refund_tell(mysqli $conn, int $userId, int $bookingId, int $amount): void {
    $q = $conn->prepare("SELECT u.phone, c.name, b.booking_date, b.start_time FROM users u, bookings b JOIN courts c ON c.court_id = b.court_id
                         WHERE u.user_id = ? AND b.booking_id = ?");
    $q->bind_param("ii", $userId, $bookingId);
    $q->execute();
    $r = $q->get_result()->fetch_assoc();
    if (!$r) return;
    $vars = ['court' => $r['name'], 'when' => $r['booking_date'] . ' ' . clock($r['start_time']), 'sar' => halalas_label($amount)];
    sms_notify((string)$r['phone'], in_both_langs(fn() => __('Wagti: the refund for your cancelled booking at :court, :when, is :sar SAR.', $vars)));
}

// A late cancel's refund still waiting, for this user: [if not rebooked,
// everything], or null.
function refund_waiting_for(mysqli $conn, int $bookingId, int $userId): ?array {
    $s = $conn->prepare("SELECT COALESCE(SUM(amount_halalas), 0) AS n, COUNT(*) AS c FROM refunds
                         WHERE booking_id = ? AND user_id = ? AND status = 'pending' AND reason = 'late'");
    $s->bind_param("ii", $bookingId, $userId);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    if (!(int)$r['c']) return null;
    $all = 0;
    foreach (booking_paid_parts($conn, $bookingId) as $p) if ($p['user'] === $userId) $all += $p['paid'];
    return [(int)$r['n'], $all];
}

// The same for everyone who paid for a booking, or null.
function refund_waiting_total(mysqli $conn, int $bookingId): ?array {
    if (!refunds_ready($conn)) return null;
    $s = $conn->prepare("SELECT COALESCE(SUM(amount_halalas), 0) AS n, COUNT(*) AS c FROM refunds WHERE booking_id = ? AND status = 'pending' AND reason = 'late'");
    $s->bind_param("i", $bookingId);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    if (!(int)$r['c']) return null;
    return [(int)$r['n'], array_sum(array_column(booking_paid_parts($conn, $bookingId), 'paid'))];
}

// What a share paid in money: its amount less points and any credit.
function share_paid_halalas(mysqli $conn, int $shareId): int {
    $s = $conn->prepare("SELECT amount_halalas FROM group_shares WHERE share_id = ?");
    $s->bind_param("i", $shareId);
    $s->execute();
    $amount = (int)($s->get_result()->fetch_assoc()['amount_halalas'] ?? 0);
    $disc = 0;
    if (function_exists('players_ready') && players_ready($conn)) {
        $d = $conn->prepare("SELECT discount_halalas FROM group_shares WHERE share_id = ?");
        $d->bind_param("i", $shareId);
        $d->execute();
        $disc = (int)$d->get_result()->fetch_assoc()['discount_halalas'];
    }
    return max(0, $amount - $disc - credit_amount($conn, 'share', $shareId));
}

// Points that paid part of a share come back whenever the money does in full
// (not on a late cancel's first half).
function points_return(mysqli $conn, int $shareId): void {
    if (!function_exists('players_ready') || !players_ready($conn)) return;
    $d = $conn->prepare("DELETE FROM player_points WHERE reason = 'discount' AND share_id = ?");
    $d->bind_param("i", $shareId);
    $d->execute();
    if ($d->affected_rows) audit('points.returned', ['share' => $shareId]);
}

// The court calls a booking off (why: court, weather or fault). Works on a
// confirmed booking until it ends, and on a group still collecting. Returns
// halalas refunded, or -1 if there was nothing to cancel. $ownerId limits it to
// that owner's courts (0 = an admin).
function court_cancel_booking(mysqli $conn, int $bookingId, string $why, int $ownerId = 0): int {
    if (!in_array($why, ['court', 'weather', 'fault'], true)) $why = 'court';
    $q = $conn->prepare("SELECT b.booking_id, b.court_id, b.booking_date, b.payment_id, c.owner_id
                         FROM bookings b JOIN courts c ON c.court_id = b.court_id
                         WHERE b.booking_id = ? AND b.status IN ('confirmed', 'pending')
                           AND TIMESTAMP(b.booking_date, b.end_time) > NOW()");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (!$b || ($ownerId && (int)$b['owner_id'] !== $ownerId)) return -1;
    // A tournament's court time goes with the tournament.
    if ($b['payment_id'] === 'tournament' && tournaments_ready($conn)) {
        $t = $conn->prepare("SELECT tournament_id FROM tournaments WHERE booking_id = ? AND status = 'open'");
        $t->bind_param("i", $bookingId);
        $t->execute();
        $tid = (int)($t->get_result()->fetch_assoc()['tournament_id'] ?? 0);
        if (!$tid) return -1;
        return tournament_cancel($conn, tournament_find($conn, $tid));
    }
    // A booking taken by phone or WhatsApp: nobody to refund or text.
    if ($b['payment_id'] === 'outside') return manual_cancel($conn, $bookingId, $ownerId ?: (int)$b['owner_id']) ? 0 : -1;
    $grp = groups_ready($conn) ? group_find($conn, 'booking', $bookingId) : null;
    // A plain pending booking (someone at the checkout) is not the court's to cancel.
    $u = $conn->prepare($grp
        ? "UPDATE bookings SET status = 'cancelled', hold_until = NULL WHERE booking_id = ? AND status IN ('confirmed', 'pending')"
        : "UPDATE bookings SET status = 'cancelled' WHERE booking_id = ? AND status = 'confirmed'");
    $u->bind_param("i", $bookingId);
    $u->execute();
    if (!$u->affected_rows) return -1;
    audit('court.booking_cancelled', ['booking' => $bookingId, 'why' => $why, 'by' => $ownerId ?: 'admin']);
    if ($grp) {
        $s = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE group_id = ? AND status = 'pending'");
        $s->bind_param("i", $grp['group_id']);
        $s->execute();
    }
    $done = cancel_refunds($conn, $bookingId, $why);
    booking_tell_cancelled($conn, $bookingId, $why, $grp);
    if (groups_ready($conn)) waitlist_sweep($conn, (int)$b['court_id'], $b['booking_date']);
    return $done;
}

// A text to everyone who paid for a booking the court called off.
function booking_tell_cancelled(mysqli $conn, int $bookingId, string $why, ?array $grp): void {
    $q = $conn->prepare("SELECT b.booking_date, b.start_time, c.name, u.phone FROM bookings b
                         JOIN courts c ON c.court_id = b.court_id JOIN users u ON u.user_id = b.user_id WHERE b.booking_id = ?");
    $q->bind_param("i", $bookingId);
    $q->execute();
    $r = $q->get_result()->fetch_assoc();
    $phones = [(string)$r['phone']];
    if ($grp) {
        $p = $conn->prepare("SELECT DISTINCT u.phone FROM group_shares s JOIN users u ON u.user_id = s.user_id WHERE s.group_id = ? AND s.status = 'paid'");
        $p->bind_param("i", $grp['group_id']);
        $p->execute();
        $phones = array_merge($phones, array_column($p->get_result()->fetch_all(MYSQLI_ASSOC), 'phone'));
    }
    $vars = ['court' => $r['name'], 'when' => $r['booking_date'] . ' ' . clock($r['start_time']), 'pct' => COURT_CANCEL_CREDIT_PERCENT];
    $text = in_both_langs(fn() => $why === 'court'
        ? __('Wagti: :court cancelled your booking on :when. Your payment is refunded in full, and you get :pct% off your next booking.', $vars)
        : __('Wagti: play at :court on :when was stopped (weather or a fault). Your payment is refunded in full.', $vars));
    foreach (array_unique(array_filter($phones)) as $phone) sms_notify((string)$phone, $text);
}

// Someone has just been confirmed on a court and time. Anyone who cancelled
// that time late (and got half back) now gets the other half: the time was
// not lost. Not when the new booking is the late canceller's own.
function refund_rebooked(mysqli $conn, int $newBookingId): int {
    if (!refunds_ready($conn) || REFUND_LATE_ONCE) return 0;      // worked out after the time instead
    $q = $conn->prepare("SELECT court_id, booking_date, start_time, end_time FROM bookings WHERE booking_id = ? AND status = 'confirmed'");
    $q->bind_param("i", $newBookingId);
    $q->execute();
    $nb = $q->get_result()->fetch_assoc();
    if (!$nb) return 0;
    $players = function_exists('booking_players') && players_ready($conn) ? booking_players($conn, $newBookingId) : [];
    $owner = $conn->prepare("SELECT user_id FROM bookings WHERE booking_id = ?");
    $owner->bind_param("i", $newBookingId);
    $owner->execute();
    $players[] = (int)$owner->get_result()->fetch_assoc()['user_id'];

    $late = $conn->prepare(
        "SELECT r.user_id, r.payment_id, r.amount_halalas, r.booking_id, r.share_id
         FROM refunds r JOIN bookings b ON b.booking_id = r.booking_id
         WHERE r.reason = 'late' AND r.status = 'done' AND b.cancel_reason = 'customer' AND b.booking_id <> ?
           AND b.court_id = ? AND " . slot_overlap_sql('b') . "
           AND NOT EXISTS (SELECT 1 FROM refunds x WHERE x.reason = 'rebooked' AND x.payment_id = r.payment_id
                             AND x.booking_id = r.booking_id AND x.share_id = r.share_id)"
    );
    $late->bind_param("iissss", $newBookingId, $nb['court_id'], ...slot_overlap_binds($nb['booking_date'], $nb['start_time'], $nb['end_time']));
    $late->execute();
    $done = 0;
    foreach ($late->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (in_array((int)$r['user_id'], $players, true)) continue;          // they booked it again themselves
        foreach (booking_paid_parts($conn, (int)$r['booking_id']) as $p) {
            if ($p['payment'] !== $r['payment_id'] || $p['share'] !== (int)$r['share_id']) continue;
            $done += refund_issue($conn, (int)$r['user_id'], $r['payment_id'], $p['paid'] - (int)$r['amount_halalas'], 'rebooked',
                                  ['booking' => (int)$r['booking_id'], 'share' => (int)$r['share_id']]);
            if ($p['share']) points_return($conn, $p['share']);
        }
    }
    return $done;
}

// Refunded so far on a booking, for this user (shown in My Bookings).
function refunded_for(mysqli $conn, int $bookingId, int $userId): int {
    $s = $conn->prepare("SELECT COALESCE(SUM(amount_halalas), 0) AS n FROM refunds WHERE booking_id = ? AND user_id = ? AND status = 'done'");
    $s->bind_param("ii", $bookingId, $userId);
    $s->execute();
    return (int)$s->get_result()->fetch_assoc()['n'];
}

// ---------------------------------------------------------------
//  The 10% credit after the court cancels
// ---------------------------------------------------------------

// The court called off this customer's booking: COURT_CANCEL_CREDIT_PERCENT
// off their next one. Once per customer per cancelled booking.
function credit_give(mysqli $conn, int $userId, int $sourceBookingId): void {
    if (COURT_CANCEL_CREDIT_PERCENT <= 0 || !refunds_ready($conn)) return;
    $pct = COURT_CANCEL_CREDIT_PERCENT;
    $c = $conn->prepare("INSERT IGNORE INTO booking_credits (user_id, percent, source_booking_id) VALUES (?, ?, ?)");
    $c->bind_param("iii", $userId, $pct, $sourceBookingId);
    $c->execute();
}

// A credit is usable for COURT_CREDIT_DAYS, or REFERRAL_CREDIT_DAYS for a
// friend's first game (migration 028). Fixed SQL, our own integer constants.
function credit_valid_sql(): string {
    global $conn;
    return ($conn instanceof mysqli && referrals_ready($conn))
        ? "created_at > NOW() - INTERVAL IF(kind = 'referral', " . REFERRAL_CREDIT_DAYS . ", " . COURT_CREDIT_DAYS . ") DAY"
        : "created_at > NOW() - INTERVAL " . COURT_CREDIT_DAYS . " DAY";
}
function credit_amount_col(): string {
    global $conn;
    return ($conn instanceof mysqli && referrals_ready($conn)) ? 'amount_halalas' : '0';
}

// The credit taken off a checkout (booking / series / share), 0 if none.
function credit_amount(mysqli $conn, string $kind, int $id): int {
    if (!refunds_ready($conn)) return 0;
    $s = $conn->prepare("SELECT COALESCE(MAX(applied_halalas), 0) AS n FROM booking_credits WHERE applied_kind = ? AND applied_id = ?");
    $s->bind_param("si", $kind, $id);
    $s->execute();
    return (int)$s->get_result()->fetch_assoc()['n'];
}

// Is the checkout a credit was put on still being paid (pending, fresh)?
function credit_target_live(mysqli $conn, ?string $kind, ?int $id): bool {
    $sql = match ($kind) {
        'booking' => "SELECT COUNT(*) AS n FROM bookings WHERE booking_id = ? AND status = 'pending' AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE",
        'series'  => "SELECT COUNT(*) AS n FROM booking_series WHERE series_id = ? AND status = 'pending' AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE",
        'share'   => "SELECT COUNT(*) AS n FROM group_shares WHERE share_id = ? AND status = 'pending' AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE",
        default   => null,
    };
    if ($sql === null) return false;
    $s = $conn->prepare($sql);
    $s->bind_param("i", $id);
    $s->execute();
    return (int)$s->get_result()->fetch_assoc()['n'] > 0;
}

// Put the customer's credit (if they have one) on this checkout, before its
// invoice is made. Returns the halalas taken off.
function credit_offer(mysqli $conn, int $userId, string $kind, int $id, int $base): int {
    if (!refunds_ready($conn)) return 0;
    if (($have = credit_amount($conn, $kind, $id)) > 0) return $have;
    $s = $conn->prepare("SELECT credit_id, percent, " . credit_amount_col() . " AS amount, applied_kind, applied_id FROM booking_credits
                         WHERE user_id = ? AND used_at IS NULL AND " . credit_valid_sql() . " ORDER BY credit_id");
    $s->bind_param("i", $userId);
    $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        if ($c['applied_kind'] !== null && credit_target_live($conn, $c['applied_kind'], (int)$c['applied_id'])) continue;
        // A percentage (the court cancelled), or a fixed amount (a friend's
        // first game: at most REFERRAL_MAX_PERCENT of the price).
        $off = (int)$c['amount'] > 0 ? min((int)$c['amount'], intdiv($base * REFERRAL_MAX_PERCENT, 100)) : intdiv($base * (int)$c['percent'], 100);
        if ($off <= 0) continue;
        $u = $conn->prepare("UPDATE booking_credits SET applied_kind = ?, applied_id = ?, applied_halalas = ? WHERE credit_id = ? AND used_at IS NULL");
        $u->bind_param("siii", $kind, $id, $off, $c['credit_id']);
        $u->execute();
        return $off;
    }
    return 0;
}

// Where the credit on a checkout came from: 'court' or 'referral'.
function credit_kind_applied(mysqli $conn, string $kind, int $id): string {
    if (!refunds_ready($conn) || !referrals_ready($conn)) return 'court';
    $s = $conn->prepare("SELECT kind FROM booking_credits WHERE applied_kind = ? AND applied_id = ? LIMIT 1");
    $s->bind_param("si", $kind, $id);
    $s->execute();
    return (string)($s->get_result()->fetch_assoc()['kind'] ?? 'court');
}

// The checkout was paid: its credit is used up.
function credit_use(mysqli $conn, string $kind, int $id): void {
    if (!refunds_ready($conn)) return;
    $u = $conn->prepare("UPDATE booking_credits SET used_at = NOW() WHERE applied_kind = ? AND applied_id = ? AND used_at IS NULL");
    $u->bind_param("si", $kind, $id);
    $u->execute();
}

// Credits not used yet and still valid: [how many, the last day the first one can be used].
function credits_waiting(mysqli $conn, int $userId): array {
    if (!refunds_ready($conn)) return [0, ''];
    $s = $conn->prepare("SELECT COUNT(*) AS n, DATE(MIN(created_at) + INTERVAL " . COURT_CREDIT_DAYS . " DAY) AS until FROM booking_credits
                         WHERE user_id = ? AND used_at IS NULL AND " . credit_valid_sql() . "");
    $s->bind_param("i", $userId);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    return [(int)$r['n'], (string)($r['until'] ?? '')];
}

// ---------------------------------------------------------------
//  The policy, as shown before payment
// ---------------------------------------------------------------

function refund_policy_html(?DateTimeImmutable $start, string $kind = 'booking'): string {
    if ($kind === 'tournament') {
        $items = [__('If the court cancels the tournament: every team\'s fee back in full, and :pct% off a booking in the next :days days for the captain.',
                     ['pct' => COURT_CANCEL_CREDIT_PERCENT, 'days' => COURT_CREDIT_DAYS])];
    } else {
        [$full, $move] = $start ? refund_deadlines($start) : [null, null];
        $when = fn(?DateTimeImmutable $d) => $d ? ltr_isolate($d->format('Y-m-d H:i')) : '';
        $items = [
            $start ? __('Cancel by :when: full refund.', ['when' => $when($full)]) : __('Cancel :hours hours or more before the time: full refund.', ['hours' => REFUND_FULL_HOURS]),
            REFUND_LATE_ONCE
                ? __('Later: once the time has passed, all of it back if someone else booked the time, :pct% if not.', ['pct' => REFUND_LATE_PERCENT])
                : __('Later: :pct% back, and the rest if someone else books the time.', ['pct' => REFUND_LATE_PERCENT]),
            $start ? __('One free move instead of cancelling, until :when.', ['when' => $when($move)]) : __('One free move instead of cancelling, up to :hours hours before.', ['hours' => MOVE_UNTIL_HOURS]),
            __('If the court cancels: full refund and :pct% off a booking in the next :days days. Weather or a fault: full refund.',
               ['pct' => COURT_CANCEL_CREDIT_PERCENT, 'days' => COURT_CREDIT_DAYS]),
        ];
        global $conn;
        if ($conn instanceof mysqli && extras_ready($conn)) $items[] = __('Extras (rackets, balls, water) always come back in full.');
        if ($kind === 'group') $items[] = __('In a group booking each share is refunded on its own, by the same rule, to whoever paid it.');
        if ($kind === 'series') $items[] = __('In a weekly booking each week follows the rule on its own date.');
    }
    return '<div class="refund-policy"><p class="refund-policy-title">' . e(__('Refund policy')) . '</p><ul>'
         . implode('', array_map(fn($t) => '<li>' . e($t) . '</li>', $items)) . '</ul></div>';
}

// The policy (and any credit) on a checkout. Before migration 011 nothing.
// $why: the credit taken off came from the court cancelling ('court') or a
// friend's first game ('referral', includes/referrals.php).
function checkout_policy_html(int $credit, ?DateTimeImmutable $start, string $kind = 'booking', string $why = 'court'): Html {
    global $conn;
    if (!($conn instanceof mysqli) || !refunds_ready($conn)) return raw('');
    $line = $credit > 0
        ? '<p class="credit-line">' . e($why === 'referral'
            ? __('Includes your invite-a-friend credit: −:sar SAR.', ['sar' => halalas_label($credit)])
            : __('Includes :pct% off, because the court cancelled an earlier booking: −:sar SAR.',
                 ['pct' => COURT_CANCEL_CREDIT_PERCENT, 'sar' => halalas_label($credit)])) . '</p>'
        : '';
    return raw($line . refund_policy_html($start, $kind));
}

// The moves_used column for a SELECT on bookings, or 0 before migration 011.
function moves_col(string $alias): string {
    global $conn;
    return ($conn instanceof mysqli && refunds_ready($conn)) ? $alias . '.moves_used' : '0';
}

// "Cancel" as the policy has it right now: the button's label and the
// question it asks. $group: the booking is a group booking; $collecting: a
// group still being paid for (every share comes back in full).
function cancel_button_text(mysqli $conn, array $b, bool $group, bool $collecting): array {
    $plain = $group ? __('Cancel this group booking? Everyone who paid a share is told by text.')
                    : ($b['series_id'] ? __('Cancel this week only?') : __('Cancel this booking?'));
    if (!refunds_ready($conn)) return [__('Cancel'), $plain];
    [$amount, $kind, $all] = refund_preview($conn, (int)$b['booking_id'], $b['booking_date'], $b['start_time']);
    if ($collecting || $kind === 'early') {
        return [__('Cancel (full refund)'), $group
            ? __('Cancel this group booking? Everyone who paid gets their share back in full.')
            : $plain . ' ' . __('You get :sar SAR back in full.', ['sar' => halalas_label($amount)])];
    }
    if (REFUND_LATE_ONCE) {
        return [__('Cancel (:pct% or all back)', ['pct' => REFUND_LATE_PERCENT]), $group
            ? __('Cancel this group booking? It is less than :hours hours away, so once the time has passed everyone who paid gets all of their share back if someone else booked the time, or :pct% if not.',
                 ['hours' => REFUND_FULL_HOURS, 'pct' => REFUND_LATE_PERCENT])
            : $plain . ' ' . __('It is less than :hours hours away. Once the time has passed you get :all SAR back if someone else booked it, or :sar SAR if not.',
                 ['hours' => REFUND_FULL_HOURS, 'all' => halalas_label($all), 'sar' => halalas_label($amount)])];
    }
    return [__('Cancel (:pct% back)', ['pct' => REFUND_LATE_PERCENT]), $group
        ? __('Cancel this group booking? It is less than :hours hours away, so everyone who paid gets :pct% of their share back now, and the rest if someone else books the time.',
             ['hours' => REFUND_FULL_HOURS, 'pct' => REFUND_LATE_PERCENT])
        : $plain . ' ' . __('It is less than :hours hours away, so you get :sar SAR back now, and the rest if someone else books the time.',
             ['hours' => REFUND_FULL_HOURS, 'sar' => halalas_label($amount)])];
}

// The court's cancel button: a reason (the court, weather, a fault) and a
// question saying what the customer gets back.
function court_cancel_form(string $action, int $bookingId): string {
    $hidden = csrf_field()->html . '<input type="hidden" name="action" value="court_cancel">'
            . '<input type="hidden" name="booking_id" value="' . $bookingId . '">';
    return view('partials/court_cancel_form.html', [
        'action'  => $action,
        'hidden'  => raw($hidden),
        'id'      => $bookingId,
        'confirm' => __('Cancel this booking? Everyone who paid is refunded in full and told by text. If the court cancels, they also get :pct% off their next booking.',
                        ['pct' => COURT_CANCEL_CREDIT_PERCENT]),
    ])->html;
}

// The court's cancel, as handled on the owner and admin pages.
function court_cancel_post(mysqli $conn, int $ownerId): void {
    $done = court_cancel_booking($conn, (int)($_POST['booking_id'] ?? 0), input($_POST, 'why'), $ownerId);
    $done < 0
        ? flash('error', __("That booking was not cancelled. It may already be cancelled."))
        : flash('success', __('Booking cancelled. :sar SAR is being refunded to whoever paid.', ['sar' => halalas_label($done)]));
}

// "Is this booking a group booking?" for a SELECT on bookings (0 before 005).
function group_flag_sql(string $alias): string {
    global $conn;
    return ($conn instanceof mysqli && groups_ready($conn))
        ? 'EXISTS (SELECT 1 FROM booking_groups g WHERE g.booking_id = ' . $alias . '.booking_id)' : '0';
}
