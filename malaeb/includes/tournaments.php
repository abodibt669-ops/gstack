<?php
// ============================================================
//  includes/tournaments.php — small tournaments.
//
//  An owner opens one on a court they own (owner/tournaments.php): a name,
//  a date and time, the team size, how many teams, the entry fee per team,
//  and the last moment to register. Opening it books the court for that
//  time, so it can't be double-booked. Teams register on tournament.php: a
//  captain names the team and pays the whole team's fee in Wagti, through
//  the same checkout and payment check as a booking. A team being paid for
//  keeps its place for PENDING_HOLD_MINUTES. The owner can cancel; every
//  captain is told by text. No refund is made by the site (none is decided):
//  paid fees stay on record and the cancellation is logged.
//
//  Off until migrations/010_tournaments.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function tournaments_ready(mysqli $conn): bool {
    return schema_ready($conn, '010_tournaments.sql', ['tournaments', 'tournament_teams']);
}

// Pure: places left, from the teams paid and those being paid for now.
function tournament_spots_left(int $max, int $paid, int $paying): int {
    return max(0, $max - $paid - $paying);
}

// Pure: can teams still register?
function tournament_open(array $t, DateTimeImmutable $now): bool {
    return $t['status'] === 'open' && $now < new DateTimeImmutable($t['register_by']);
}

// Which tournaments the list shows: a day one until its day; a monthly one
// until the end of its month (with migration 018).
function tournament_listed_sql(): string {
    global $conn;
    return ($conn instanceof mysqli && function_exists('leagues_ready') && leagues_ready($conn))
        ? "(t.play_date >= CURDATE() OR (t.kind = 'monthly' AND t.league_month >= DATE_FORMAT(CURDATE(), '%Y-%m')))"
        : 't.play_date >= CURDATE()';
}

function tournament_find(mysqli $conn, int $id): ?array {
    $stmt = $conn->prepare(
        "SELECT t.*, c.name AS court_name, c.sport_type, c.location,
                (SELECT COUNT(*) FROM tournament_teams x WHERE x.tournament_id = t.tournament_id AND x.status = 'paid') AS paid,
                (SELECT COUNT(*) FROM tournament_teams x WHERE x.tournament_id = t.tournament_id AND x.status = 'pending'
                   AND x.created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE) AS paying
         FROM tournaments t JOIN courts c ON c.court_id = t.court_id WHERE t.tournament_id = ?"
    );
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function tournament_teams(mysqli $conn, int $id): array {
    $stmt = $conn->prepare("SELECT team_id, team_name, captain_id, status FROM tournament_teams WHERE tournament_id = ? AND status = 'paid' ORDER BY paid_at, team_id");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Cancel a tournament: the court is free again, captains are told, and every
// paid team's fee comes back in full, with the court-cancel credit for the
// captain (includes/refunds.php). Returns halalas refunded, -1 if it was not open.
// $why: 'court' (the owner cancelled) or 'few' (a monthly tournament that did
// not get two teams: fees back, no court credit).
function tournament_cancel(mysqli $conn, array $t, string $why = 'court'): int {
    $c = $conn->prepare("UPDATE tournaments SET status = 'cancelled' WHERE tournament_id = ? AND status = 'open'");
    $c->bind_param("i", $t['tournament_id']);
    $c->execute();
    if (!$c->affected_rows) return -1;
    if ($t['booking_id']) {
        $b = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
        $b->bind_param("i", $t['booking_id']);
        $b->execute();
    }
    $nights = function_exists('leagues_ready') && leagues_ready($conn) ? league_nights($conn, (int)$t['tournament_id']) : [];
    foreach ($nights as $nt) {                                   // a monthly tournament's other match nights
        $b = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
        $b->bind_param("i", $nt['booking_id']);
        $b->execute();
    }
    $x = $conn->prepare("UPDATE tournament_teams SET status = 'cancelled' WHERE tournament_id = ? AND status = 'pending'");
    $x->bind_param("i", $t['tournament_id']);
    $x->execute();
    $p = $conn->prepare("SELECT DISTINCT u.phone FROM tournament_teams x JOIN users u ON u.user_id = x.captain_id WHERE x.tournament_id = ? AND x.status = 'paid'");
    $p->bind_param("i", $t['tournament_id']);
    $p->execute();
    $captains = $p->get_result()->fetch_all(MYSQLI_ASSOC);   // read before the next query
    $vars = ['name' => $t['name'], 'when' => $t['play_date'], 'pct' => defined('COURT_CANCEL_CREDIT_PERCENT') ? COURT_CANCEL_CREDIT_PERCENT : 0];
    $text = $why === 'few' ? in_both_langs(fn() => __('Wagti: the tournament :name did not get enough teams, so it will not be played. Your fee is refunded in full.', $vars))
        : in_both_langs(fn() => function_exists('refunds_ready') && refunds_ready($conn)
        ? __('Wagti: the tournament :name on :when was cancelled by the court. Your fee is refunded in full, and you get :pct% off your next booking.', $vars)
        : __('Wagti: the tournament :name on :when was cancelled by the court.', $vars));
    foreach ($captains as $r) sms_notify((string)$r['phone'], $text);
    audit('tournament.cancelled', ['tournament' => (int)$t['tournament_id'], 'paid_teams' => (int)$t['paid'], 'why' => $why]);
    $refunded = 0;
    if (function_exists('refunds_ready') && refunds_ready($conn)) {
        $paid = $conn->prepare("SELECT team_id, captain_id, payment_id FROM tournament_teams WHERE tournament_id = ? AND status = 'paid'");
        $paid->bind_param("i", $t['tournament_id']);
        $paid->execute();
        foreach ($paid->get_result()->fetch_all(MYSQLI_ASSOC) as $team) {
            $refunded += refund_issue($conn, (int)$team['captain_id'], (string)$team['payment_id'], (int)$t['fee_halalas'], 'court',
                                      ['booking' => (int)$t['booking_id'], 'team' => (int)$team['team_id']]);
            if ($why === 'court') credit_give($conn, (int)$team['captain_id'], (int)$t['booking_id']);
        }
    }
    if (function_exists('waitlist_sweep') && groups_ready($conn)) {
        foreach (array_unique(array_merge([$t['play_date']], array_column($nights, 'play_date'))) as $d) waitlist_sweep($conn, (int)$t['court_id'], $d);
    }
    return $refunded;
}
