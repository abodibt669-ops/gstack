<?php
// ============================================================
//  includes/groups.php — group booking (الحجز الجماعي).
//
//  The flow:
//    booking.php     the organiser books for N players. The booking is saved
//                    as pending (unpaid), with a group and the organiser's own
//                    share, and they pay that share first (group_pay.php).
//    group_callback  once the organiser's share is paid, the slot is held
//                    until the group's deadline (bookings.hold_until), and the
//                    organiser gets the link to send: group.php?t=<token>.
//    group.php       each friend opens the link, logs in (or signs up) and
//                    pays their own share. The organiser can also pay for all
//                    the places still open at once.
//    confirmed       when every place is paid for, the booking is confirmed,
//                    exactly like a booking paid in one go.
//    not in time     config/groups.php: GROUP_UNPAID_POLICY says what happens
//                    when the deadline comes and places are still unpaid.
//
//  Shares are worked out in halalas: everyone pays the same, and the
//  organiser's share takes the few halalas of rounding, so the shares always
//  add up to exactly the booking's price.
//
//  A share is a payment like a booking's: an invoice is made for it, and the
//  payment coming back is checked against that invoice before it counts
//  (moyasar_verify_payment). A pending share keeps its place for
//  PENDING_HOLD_MINUTES, the same as a pending booking keeps its slot.
//
//  Nothing here runs before migrations/005_group_booking_and_waitlist.sql:
//  on an older database the booking page books for one, as before.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/../config/groups.php';
require_once __DIR__ . '/otp.php';          // the text-message sender and phone masking
require_once __DIR__ . '/waitlist.php';

// ---------------------------------------------------------------
//  Pure helpers (no database). tests/group_tests.php covers these.
// ---------------------------------------------------------------

// [organiser's share, everyone else's share], in halalas.
function group_split(int $totalHalalas, int $players): array {
    $each = intdiv($totalHalalas, $players);
    return [$totalHalalas - $each * ($players - 1), $each];
}

// When friends must have paid by: GROUP_PAY_HOURS from now, but never later
// than GROUP_CLOSE_BEFORE_START_MINUTES before the game. Null when that leaves
// friends less than GROUP_MIN_PAY_MINUTES, which is too late for a group.
function group_pay_by(DateTimeImmutable $now, DateTimeImmutable $start): ?DateTimeImmutable {
    $byHours = $now->modify('+' . GROUP_PAY_HOURS . ' hours');
    $closes  = $start->modify('-' . GROUP_CLOSE_BEFORE_START_MINUTES . ' minutes');
    $payBy   = $byHours < $closes ? $byHours : $closes;
    return $payBy >= $now->modify('+' . GROUP_MIN_PAY_MINUTES . ' minutes') ? $payBy : null;
}

// How long the slot stays held for the group once the organiser has paid:
// to the deadline, plus the organiser's extra time under the 'organizer'
// policy (never past the start of the game).
function group_hold_until(DateTimeImmutable $payBy, DateTimeImmutable $start, string $policy): DateTimeImmutable {
    if ($policy !== 'organizer') return $payBy;
    $extra = $payBy->modify('+' . GROUP_ORGANIZER_MINUTES . ' minutes');
    return $extra < $start ? $extra : $start;
}

// Where a group stands, from its row: collecting (friends paying), organizer
// (deadline passed, the organiser may still pay the rest), confirmed,
// cancelled, or unpaid (the organiser has not paid their own share yet).
function group_stage(array $g, DateTimeImmutable $now): string {
    if ($g['status'] === 'confirmed') return 'confirmed';
    if ($g['status'] !== 'pending') return 'cancelled';
    if ($g['hold_until'] === null) return 'unpaid';
    $holdUntil = new DateTimeImmutable($g['hold_until']);
    if ($now >= $holdUntil) return 'cancelled';             // group_settle() will write it down
    return $now < new DateTimeImmutable($g['pay_by']) ? 'collecting' : 'organizer';
}

// The link friends get. 128 random bits: not guessable, not sequential.
function group_new_token(): string {
    return bin2hex(random_bytes(16));
}

function group_token_ok(string $t): bool {
    return (bool)preg_match('/^[0-9a-f]{32}$/', $t);
}

function halalas_label(int $halalas): string {
    return number_format($halalas / 100, 2);
}

// ---------------------------------------------------------------
//  Database
// ---------------------------------------------------------------

// Has migrations/005 run? Asked once per request.
function groups_ready(mysqli $conn): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    $r = $conn->query(
        "SELECT (SELECT COUNT(*) FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('booking_groups', 'group_shares', 'waitlist'))
              + (SELECT COUNT(*) FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'hold_until') AS n"
    )->fetch_assoc();
    $ready = (int)$r['n'] === 4;
    if (!$ready) {
        error_log('Wagti: group booking and the waiting list are OFF until migrations/005_group_booking_and_waitlist.sql has run.');
    }
    return $ready;
}

// The "this slot is taken" condition every slot check uses, for a bookings
// row (optionally aliased): confirmed, or pending and still holding its slot.
// A pending booking holds it for PENDING_HOLD_MINUTES after it was made, or,
// for a group whose organiser has paid, until hold_until.
function slot_busy(string $alias = ''): string {
    global $conn;
    $p = $alias === '' ? '' : $alias . '.';
    $hold = "{$p}created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE";
    if ($conn instanceof mysqli && groups_ready($conn)) {
        $hold = "({$hold} OR {$p}hold_until > NOW())";
    }
    return "({$p}status = 'confirmed' OR ({$p}status = 'pending' AND {$hold}))";
}

// One group with its booking, by the link's token or by the booking.
function group_find(mysqli $conn, string $by, string|int $value, bool $lock = false): ?array {
    // One of three fixed column names, never anything from the request.
    $col  = $by === 'token' ? 'g.token' : ($by === 'group' ? 'g.group_id' : 'g.booking_id');
    $type = $by === 'token' ? 's' : 'i';
    $forUpdate = $lock ? ' FOR UPDATE' : '';
    $stmt = $conn->prepare(
        "SELECT g.group_id, g.booking_id, g.token, g.players, g.first_halalas, g.share_halalas,
                g.pay_by, g.unpaid_policy,
                b.user_id AS organizer_id, b.court_id, b.booking_date, b.start_time, b.end_time,
                b.total_price, b.status, b.hold_until,
                c.name AS court_name, c.sport_type, c.location, u.full_name AS organizer_name
         FROM booking_groups g
         JOIN bookings b ON b.booking_id = g.booking_id
         JOIN courts c   ON c.court_id   = b.court_id
         JOIN users u    ON u.user_id    = b.user_id
         WHERE {$col} = ?" . $forUpdate
    );
    $stmt->bind_param($type, $value);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Places paid for, and places held by a share still being paid for.
function group_counts(mysqli $conn, int $groupId, int $exceptUser = 0): array {
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(CASE WHEN status = 'paid' THEN covers END), 0) AS paid,
                COALESCE(SUM(CASE WHEN status = 'pending' AND user_id <> ?
                                   AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE
                                  THEN covers END), 0) AS paying
         FROM group_shares WHERE group_id = ?"
    );
    $stmt->bind_param("ii", $exceptUser, $groupId);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    return ['paid' => (int)$r['paid'], 'paying' => (int)$r['paying']];
}

// Who has paid, for the group page: first names only, and only to people
// holding the link.
function group_payers(mysqli $conn, int $groupId): array {
    $stmt = $conn->prepare(
        "SELECT s.user_id, s.covers, u.full_name FROM group_shares s JOIN users u ON u.user_id = s.user_id
         WHERE s.group_id = ? AND s.status = 'paid' ORDER BY s.paid_at, s.share_id"
    );
    $stmt->bind_param("i", $groupId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function group_user_share(mysqli $conn, int $groupId, int $userId): ?array {
    $stmt = $conn->prepare(
        "SELECT share_id, covers, amount_halalas, status,
                created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS fresh
         FROM group_shares WHERE group_id = ? AND user_id = ? AND status IN ('pending', 'paid')
         ORDER BY status = 'paid' DESC, share_id DESC LIMIT 1"
    );
    $stmt->bind_param("ii", $groupId, $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Make the group for a booking booking.php has just saved, with the
// organiser's own share. Runs inside booking.php's transaction.
function group_create(mysqli $conn, int $bookingId, int $organizerId, int $players, float $total, DateTimeImmutable $payBy): int {
    [$first, $each] = group_split(payment_amount_halalas($total), $players);
    $token  = group_new_token();
    $payByS = $payBy->format('Y-m-d H:i:s');
    $policy = GROUP_UNPAID_POLICY;
    $g = $conn->prepare(
        "INSERT INTO booking_groups (booking_id, token, players, first_halalas, share_halalas, pay_by, unpaid_policy)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $g->bind_param("isiiiss", $bookingId, $token, $players, $first, $each, $payByS, $policy);
    $g->execute();
    $groupId = $conn->insert_id;
    $s = $conn->prepare("INSERT INTO group_shares (group_id, user_id, covers, amount_halalas) VALUES (?, ?, 1, ?)");
    $s->bind_param("iii", $groupId, $organizerId, $first);
    $s->execute();
    return (int)$conn->insert_id;
}

// A share to pay for. $kind is 'own' (one place, for a friend) or 'rest'
// (the organiser, every place still open). Returns ['share' => id] or
// ['error' => reason]. Locks the group, so two friends can never both get the
// last place.
function group_open_share(mysqli $conn, int $groupId, int $userId, string $kind): array {
    $conn->begin_transaction();
    try {
        $g = group_find($conn, 'group', $groupId, true);
        $stage = $g ? group_stage($g, new DateTimeImmutable()) : 'cancelled';
        $isOrganizer = $g && (int)$g['organizer_id'] === $userId;
        $fail = function (string $why) use ($conn): array { $conn->rollback(); return ['error' => $why]; };

        if ($stage === 'confirmed') return $fail('confirmed');
        if (!in_array($stage, ['collecting', 'organizer'], true)) return $fail('closed');

        $mine = group_user_share($conn, $groupId, $userId);
        if ($kind === 'own') {
            if ($isOrganizer) return $fail('organizer');            // theirs is paid already
            if ($stage !== 'collecting') return $fail('late');
            if ($mine && $mine['status'] === 'paid') return $fail('already');
            if ($mine && (int)$mine['fresh'] === 1) { $conn->commit(); return ['share' => (int)$mine['share_id']]; }
            $covers = 1;
            $amount = (int)$g['share_halalas'];
        } else {
            if (!$isOrganizer) return $fail('not_organizer');
            if ($stage === 'organizer' && $g['unpaid_policy'] !== 'organizer') return $fail('late');
            // Their own earlier unfinished payment for the rest is replaced.
            $old = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE group_id = ? AND user_id = ? AND status = 'pending'");
            $old->bind_param("ii", $groupId, $userId);
            $old->execute();
            $covers = 0;                                            // worked out below
            $amount = 0;
        }

        $n = group_counts($conn, $groupId, $userId);
        $open = (int)$g['players'] - $n['paid'] - $n['paying'];
        if ($open < 1) return $fail($n['paying'] > 0 ? 'busy' : 'full');
        if ($kind === 'rest') {
            $covers = $open;
            $amount = $open * (int)$g['share_halalas'];
        }

        $ins = $conn->prepare("INSERT INTO group_shares (group_id, user_id, covers, amount_halalas) VALUES (?, ?, ?, ?)");
        $ins->bind_param("iiii", $groupId, $userId, $covers, $amount);
        $ins->execute();
        $shareId = (int)$conn->insert_id;
        $conn->commit();
        audit('group.share_opened', ['group' => $groupId, 'share' => $shareId, 'covers' => $covers]);
        return ['share' => $shareId];
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
}

// A share whose payment has been verified. Returns what happened:
//   paid       counted; places are still open
//   confirmed  that was the last place: the booking is confirmed
//   already    this share was paid before (a reload)
//   closed     the group was cancelled or finished while they paid
//   full       every place was paid for by others meanwhile
//   taken      the last place was paid, but the slot had gone to someone else
// The last three mean money came in that no place answers: it is logged and
// refunded in full (includes/refunds.php).
function group_share_paid(mysqli $conn, int $shareId, string $paymentId): string {
    $conn->begin_transaction();
    try {
        $s = $conn->prepare("SELECT share_id, group_id, user_id, covers, status FROM group_shares WHERE share_id = ? FOR UPDATE");
        $s->bind_param("i", $shareId);
        $s->execute();
        $share = $s->get_result()->fetch_assoc();
        if (!$share) { $conn->rollback(); return 'closed'; }
        $g = group_find($conn, 'group', (int)$share['group_id'], true);
        if ($share['status'] === 'paid') { $conn->commit(); return 'already'; }

        $now = new DateTimeImmutable();
        $stage = group_stage($g, $now);
        $isFirst = (int)$share['user_id'] === (int)$g['organizer_id'] && $g['hold_until'] === null;
        $n = group_counts($conn, (int)$g['group_id']);
        $outcome = match (true) {
            $share['status'] !== 'pending', $g['status'] !== 'pending' => 'closed',
            !$isFirst && $stage === 'cancelled'                          => 'closed',
            $n['paid'] + (int)$share['covers'] > (int)$g['players']      => 'full',
            default                                                      => 'paid',
        };
        if ($outcome !== 'paid') {
            $x = $conn->prepare("UPDATE group_shares SET status = 'cancelled', payment_id = ? WHERE share_id = ?");
            $x->bind_param("si", $paymentId, $shareId);
            $x->execute();
            $conn->commit();
            audit('group.paid_but_no_place', ['group' => (int)$g['group_id'], 'share' => $shareId, 'payment' => $paymentId, 'why' => $outcome]);
            if (function_exists('refund_no_place')) {
                refund_no_place($conn, (int)$share['user_id'], $paymentId, share_paid_halalas($conn, $shareId), ['booking' => (int)$g['booking_id'], 'share' => $shareId]);
            }
            return $outcome;
        }

        $up = $conn->prepare("UPDATE group_shares SET status = 'paid', payment_id = ?, paid_at = NOW() WHERE share_id = ? AND status = 'pending'");
        $up->bind_param("si", $paymentId, $shareId);
        $up->execute();
        // Points that paid part of this share are spent now, not before: an
        // unfinished payment never costs anyone their points.
        if (function_exists('players_ready') && players_ready($conn)) {
            $pq = $conn->prepare("SELECT points_used FROM group_shares WHERE share_id = ?");
            $pq->bind_param("i", $shareId);
            $pq->execute();
            $used = (int)$pq->get_result()->fetch_assoc()['points_used'];
            if ($used > 0) {
                $neg = -$used;
                $sp = $conn->prepare("INSERT IGNORE INTO player_points (user_id, points, reason, share_id) VALUES (?, ?, 'discount', ?)");
                $sp->bind_param("iii", $share['user_id'], $neg, $shareId);
                $sp->execute();
            }
        }
        $paid = $n['paid'] + (int)$share['covers'];

        if ($isFirst && group_slot_clash($conn, $g)) {
            // Their first payment came in after the usual hold ran out, and
            // the slot has gone to someone else meanwhile.
            $c = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
            $c->bind_param("i", $g['booking_id']);
            $c->execute();
            $conn->commit();
            audit('group.paid_but_slot_taken', ['group' => (int)$g['group_id'], 'booking' => (int)$g['booking_id']]);
            if (function_exists('cancel_refunds')) cancel_refunds($conn, (int)$g['booking_id'], 'unfilled');
            return 'taken';
        }
        if ($isFirst) {
            // The organiser has put money down: now the slot is held for the
            // friends, until the deadline (and the organiser's extra time).
            $start = new DateTimeImmutable($g['booking_date'] . ' ' . $g['start_time']);
            $hold  = group_hold_until(new DateTimeImmutable($g['pay_by']), $start, $g['unpaid_policy'])->format('Y-m-d H:i:s');
            $h = $conn->prepare("UPDATE bookings SET hold_until = ? WHERE booking_id = ? AND status = 'pending'");
            $h->bind_param("si", $hold, $g['booking_id']);
            $h->execute();
        }

        if ($paid < (int)$g['players']) {
            $conn->commit();
            audit('group.share_paid', ['group' => (int)$g['group_id'], 'share' => $shareId, 'paid' => $paid, 'of' => (int)$g['players']]);
            return 'paid';
        }

        // Every place is paid for. Re-check the slot, as payment_callback.php
        // does, in case the hold ran out and someone else booked it.
        if (group_slot_clash($conn, $g)) {
            $c = $conn->prepare("UPDATE bookings SET status = 'cancelled', hold_until = NULL WHERE booking_id = ?");
            $c->bind_param("i", $g['booking_id']);
            $c->execute();
            $conn->commit();
            audit('group.paid_but_slot_taken', ['group' => (int)$g['group_id'], 'booking' => (int)$g['booking_id']]);
            if (function_exists('cancel_refunds')) cancel_refunds($conn, (int)$g['booking_id'], 'unfilled');
            group_tell($conn, $g, 'taken');
            return 'taken';
        }
        $ok = $conn->prepare("UPDATE bookings SET status = 'confirmed', hold_until = NULL, payment_id = 'group' WHERE booking_id = ? AND status = 'pending'");
        $ok->bind_param("i", $g['booking_id']);
        $ok->execute();
        $conn->commit();
        audit('group.confirmed', ['group' => (int)$g['group_id'], 'booking' => (int)$g['booking_id'], 'players' => (int)$g['players']]);
        group_tell($conn, $g, 'confirmed');
        if (function_exists('refund_rebooked')) refund_rebooked($conn, (int)$g['booking_id']);
        return 'confirmed';
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
}

// Is the group's slot taken by any other booking right now?
function group_slot_clash(mysqli $conn, array $g): bool {
    $chk = $conn->prepare(
        "SELECT COUNT(*) AS n FROM bookings
         WHERE court_id = ? AND booking_date = ? AND start_time < ? AND end_time > ?
           AND booking_id <> ? AND " . slot_busy() . " FOR UPDATE"
    );
    $chk->bind_param("isssi", $g['court_id'], $g['booking_date'], $g['end_time'], $g['start_time'], $g['booking_id']);
    $chk->execute();
    return (int)$chk->get_result()->fetch_assoc()['n'] > 0;
}

// Group bookings whose time ran out: cancelled, the unfinished shares with
// them, the players told, and anyone waiting for the slot alerted. Also tells
// an organiser, once, when the deadline passes and they may pay the rest.
// Cheap enough to run on the pages that show groups (and from
// tools/run_jobs.php on a schedule).
function group_settle(mysqli $conn): void {
    if (!groups_ready($conn)) return;
    $gone = $conn->query(
        "SELECT g.group_id FROM booking_groups g JOIN bookings b ON b.booking_id = g.booking_id
         WHERE b.status = 'pending'
           AND b.created_at <= NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE
           AND (b.hold_until IS NULL OR b.hold_until <= NOW())
         LIMIT 50"
    )->fetch_all(MYSQLI_ASSOC);
    foreach ($gone as $row) {
        $g = group_find($conn, 'group', (int)$row['group_id']);
        $c = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ? AND status = 'pending'");
        $c->bind_param("i", $g['booking_id']);
        $c->execute();
        if (!$c->affected_rows) continue;                        // another request got there first
        $s = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE group_id = ? AND status = 'pending'");
        $s->bind_param("i", $g['group_id']);
        $s->execute();
        $n = group_counts($conn, (int)$g['group_id']);
        audit('group.not_paid_in_time', ['group' => (int)$g['group_id'], 'booking' => (int)$g['booking_id'],
                                          'paid' => $n['paid'], 'of' => (int)$g['players']]);
        if (function_exists('cancel_refunds')) cancel_refunds($conn, (int)$g['booking_id'], 'unfilled');
        if ($g['hold_until'] !== null) group_tell($conn, $g, 'cancelled');
        waitlist_sweep($conn, (int)$g['court_id'], $g['booking_date']);
    }

    // Deadline passed under the 'organizer' policy: tell the organiser once.
    $due = $conn->query(
        "SELECT g.group_id FROM booking_groups g JOIN bookings b ON b.booking_id = g.booking_id
         WHERE b.status = 'pending' AND b.hold_until > NOW() AND g.pay_by <= NOW()
           AND g.unpaid_policy = 'organizer' AND g.reminded_at IS NULL
         LIMIT 50"
    )->fetch_all(MYSQLI_ASSOC);
    foreach ($due as $row) {
        $m = $conn->prepare("UPDATE booking_groups SET reminded_at = NOW() WHERE group_id = ? AND reminded_at IS NULL");
        $m->bind_param("i", $row['group_id']);
        $m->execute();
        if ($m->affected_rows) group_tell($conn, group_find($conn, 'group', (int)$row['group_id']), 'your_turn');
    }
}

// A text to the people in a group: everyone who paid (confirmed, cancelled,
// taken, called_off), or the organiser alone (your_turn).
function group_tell(mysqli $conn, array $g, string $what): void {
    $stmt = $conn->prepare(
        "SELECT DISTINCT u.phone FROM group_shares s JOIN users u ON u.user_id = s.user_id
         WHERE s.group_id = ? AND (s.status = 'paid' OR s.user_id = ?)"
    );
    $stmt->bind_param("ii", $g['group_id'], $g['organizer_id']);
    $stmt->execute();
    $phones = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'phone');
    if ($what === 'your_turn') {
        $o = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
        $o->bind_param("i", $g['organizer_id']);
        $o->execute();
        $phones = [(string)($o->get_result()->fetch_assoc()['phone'] ?? '')];
    }
    $vars = ['court' => $g['court_name'], 'when' => $g['booking_date'] . ' ' . substr($g['start_time'], 0, 5)];
    $text = in_both_langs(fn() => match ($what) {
        'confirmed' => __('Wagti: everyone has paid. Your group booking at :court, :when, is confirmed.', $vars),
        'cancelled' => __('Wagti: not every place was paid in time, so the group booking at :court, :when, was cancelled.', $vars),
        'taken'     => __('Wagti: the group booking at :court, :when, could not be kept: the time was taken.', $vars),
        'called_off'=> __('Wagti: the group booking at :court, :when, was cancelled.', $vars),
        default     => __('Wagti: not everyone paid by the deadline for :court, :when. You can pay for the open places in My Bookings before the booking is cancelled.', $vars),
    });
    foreach (array_unique(array_filter($phones)) as $phone) sms_notify((string)$phone, $text);
}
