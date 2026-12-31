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

// Cancel a tournament: the court is free again, captains are told.
function tournament_cancel(mysqli $conn, array $t): void {
    $c = $conn->prepare("UPDATE tournaments SET status = 'cancelled' WHERE tournament_id = ? AND status = 'open'");
    $c->bind_param("i", $t['tournament_id']);
    $c->execute();
    if (!$c->affected_rows) return;
    if ($t['booking_id']) {
        $b = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
        $b->bind_param("i", $t['booking_id']);
        $b->execute();
    }
    $x = $conn->prepare("UPDATE tournament_teams SET status = 'cancelled' WHERE tournament_id = ? AND status = 'pending'");
    $x->bind_param("i", $t['tournament_id']);
    $x->execute();
    $p = $conn->prepare("SELECT DISTINCT u.phone FROM tournament_teams x JOIN users u ON u.user_id = x.captain_id WHERE x.tournament_id = ? AND x.status = 'paid'");
    $p->bind_param("i", $t['tournament_id']);
    $p->execute();
    $vars = ['name' => $t['name'], 'when' => $t['play_date']];
    $text = in_both_langs(fn() => __('Wagti: the tournament :name on :when was cancelled by the court.', $vars));
    foreach ($p->get_result()->fetch_all(MYSQLI_ASSOC) as $r) sms_notify((string)$r['phone'], $text);
    audit('tournament.cancelled', ['tournament' => (int)$t['tournament_id'], 'paid_teams' => (int)$t['paid']]);
    if (function_exists('waitlist_sweep') && groups_ready($conn)) waitlist_sweep($conn, (int)$t['court_id'], $t['play_date']);
}
