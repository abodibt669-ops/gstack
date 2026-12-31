<?php
// ============================================================
//  includes/players.php — player cards, ratings and points.
//
//  Card (player.php): what a player plays, their position and level per
//  sport, their district (for "nearby"), and whether teams may invite them.
//  Ratings (rate.php): after a match, its players rate each other 1-5; the
//  average shows on the card once RATING_MIN_SHOWN people have rated.
//  Points: each player earns POINTS_PER_MATCH for every match they played,
//  whatever team they were in; points can pay part of that player's own
//  share in a group booking (never anyone else's, never a whole booking).
//
//  What other players can see on a card, and nothing else: first name,
//  district, sports with position and level, open to invites or not, the
//  average rating (once enough people rated) and how many rated, matches
//  played, points. Never: surname, phone, email, or who gave which rating.
//
//  Off until migrations/008_player_cards.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/../config/districts.php';

const PLAYER_LEVELS = ['beginner' => 'Beginner', 'intermediate' => 'Intermediate', 'advanced' => 'Advanced'];
// Positions per sport: stored key => shown label.
const PLAYER_POSITIONS = [
    'Football'   => ['goalkeeper' => 'Goalkeeper', 'defender' => 'Defender', 'midfielder' => 'Midfielder', 'striker' => 'Striker'],
    'Padel'      => ['left' => 'Left side', 'right' => 'Right side', 'either' => 'Either side'],
    'Basketball' => ['guard' => 'Guard', 'forward' => 'Forward', 'center' => 'Center'],
    'Volleyball' => ['setter' => 'Setter', 'hitter' => 'Hitter', 'blocker' => 'Blocker', 'libero' => 'Libero'],
    'Tennis'     => ['singles' => 'Singles', 'doubles' => 'Doubles'],
];

function players_ready(mysqli $conn): bool {
    return schema_ready($conn, '008_player_cards.sql', ['player_profiles', 'player_sports', 'player_ratings', 'player_points', 'group_shares.discount_halalas']);
}

// ---------------------------------------------------------------
//  Pure helpers. tests/feature_tests.php covers these.
// ---------------------------------------------------------------

// A court's district, from the start of its location text.
function district_of(string $location): ?string {
    foreach (array_keys(DISTRICTS) as $d) {
        if (stripos($location, $d) === 0) return $d;
    }
    return null;
}

// Straight-line km between two districts' centres (haversine); null if unknown.
function district_km(?string $a, ?string $b): ?float {
    if (!isset(DISTRICTS[$a], DISTRICTS[$b])) return null;
    [$la1, $lo1] = array_map('deg2rad', DISTRICTS[$a]);
    [$la2, $lo2] = array_map('deg2rad', DISTRICTS[$b]);
    $h = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(($lo2 - $lo1) / 2) ** 2;
    return round(6371 * 2 * asin(min(1, sqrt($h))), 1);
}

// How many points may pay for a share, and what they take off:
// [points, halalas]. At most POINTS_MAX_SHARE_PERCENT of the share, whole
// points only.
function points_discount(int $balance, int $shareHalalas): array {
    $cap = intdiv($shareHalalas * POINTS_MAX_SHARE_PERCENT, 100);
    $points = max(0, min($balance, intdiv($cap, POINT_VALUE_HALALAS)));
    return [$points, $points * POINT_VALUE_HALALAS];
}

function position_label(string $sport, string $pos): string {
    return __(PLAYER_POSITIONS[$sport][$pos] ?? $pos);
}

function stars_text(float $avg): string {
    return str_repeat('★', (int)round($avg)) . str_repeat('☆', 5 - (int)round($avg));
}

// ---------------------------------------------------------------
//  Database
// ---------------------------------------------------------------

function points_balance(mysqli $conn, int $userId): int {
    if (!players_ready($conn)) return 0;
    $stmt = $conn->prepare("SELECT COALESCE(SUM(points), 0) AS p FROM player_points WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_assoc()['p'];
}

// Points not already set aside for a share this player is paying right now.
function points_available(mysqli $conn, int $userId, int $exceptShare = 0): int {
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(points_used), 0) AS r FROM group_shares
         WHERE user_id = ? AND status = 'pending' AND share_id <> ?
           AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE"
    );
    $stmt->bind_param("ii", $userId, $exceptShare);
    $stmt->execute();
    $reserved = (int)$stmt->get_result()->fetch_assoc()['r'];   // read before the next query
    return max(0, points_balance($conn, $userId) - $reserved);
}

// Everyone who played in a booking: the booker, plus anyone who paid a share
// of it (a group). Only confirmed bookings count as played.
function booking_players(mysqli $conn, int $bookingId): array {
    $stmt = $conn->prepare(
        "SELECT b.user_id FROM bookings b WHERE b.booking_id = ? AND b.status = 'confirmed'
         UNION
         SELECT s.user_id FROM booking_groups g JOIN group_shares s ON s.group_id = g.group_id
         JOIN bookings b ON b.booking_id = g.booking_id
         WHERE g.booking_id = ? AND s.status = 'paid' AND b.status = 'confirmed'"
    );
    $stmt->bind_param("ii", $bookingId, $bookingId);
    $stmt->execute();
    return array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id'));
}

// Points for every match that has ended (each player once per match). Runs on
// the pages that show points, and from tools/run_jobs.php.
function points_award_matches(mysqli $conn): int {
    if (!players_ready($conn) || POINTS_PER_MATCH <= 0) return 0;
    $done = $conn->query(
        "SELECT b.booking_id FROM bookings b
         WHERE b.status = 'confirmed' AND TIMESTAMP(b.booking_date, b.end_time) <= NOW()
           AND b.booking_date >= CURDATE() - INTERVAL 60 DAY AND b.total_price > 0
           AND NOT EXISTS (SELECT 1 FROM player_points p WHERE p.reason = 'match' AND p.booking_id = b.booking_id)
         LIMIT 200"
    )->fetch_all(MYSQLI_ASSOC);
    $ins = $conn->prepare("INSERT IGNORE INTO player_points (user_id, points, reason, booking_id) VALUES (?, ?, 'match', ?)");
    $n = 0;
    $pts = POINTS_PER_MATCH;
    foreach ($done as $b) {
        foreach (booking_players($conn, (int)$b['booking_id']) as $uid) {
            $ins->bind_param("iii", $uid, $pts, $b['booking_id']);
            $ins->execute();
            $n += $ins->affected_rows;
        }
    }
    return $n;
}

// One player's card, as anyone may see it (see the list at the top).
function player_card(mysqli $conn, int $userId): ?array {
    $u = $conn->prepare(
        "SELECT u.user_id, u.full_name, p.district, COALESCE(p.open_to_invites, 1) AS open_to_invites,
                p.user_id IS NOT NULL AS has_card
         FROM users u LEFT JOIN player_profiles p ON p.user_id = u.user_id WHERE u.user_id = ? AND u.role = 'customer'"
    );
    $u->bind_param("i", $userId);
    $u->execute();
    $card = $u->get_result()->fetch_assoc();
    if (!$card) return null;
    $card['first_name'] = explode(' ', trim($card['full_name']))[0];
    $s = $conn->prepare("SELECT sport, position, level FROM player_sports WHERE user_id = ? ORDER BY FIELD(sport, 'Football', 'Padel', 'Basketball', 'Volleyball', 'Tennis')");
    $s->bind_param("i", $userId);
    $s->execute();
    $card['sports'] = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $r = $conn->prepare("SELECT COUNT(DISTINCT rater_id) AS raters, AVG(stars) AS avg FROM player_ratings WHERE rated_id = ?");
    $r->bind_param("i", $userId);
    $r->execute();
    $rt = $r->get_result()->fetch_assoc();
    $card['raters'] = (int)$rt['raters'];
    $card['rating'] = $card['raters'] >= RATING_MIN_SHOWN ? round((float)$rt['avg'], 1) : null;
    $m = $conn->prepare("SELECT COUNT(*) AS n FROM player_points WHERE user_id = ? AND reason = 'match'");
    $m->bind_param("i", $userId);
    $m->execute();
    $card['matches'] = (int)$m->get_result()->fetch_assoc()['n'];
    $card['points'] = points_balance($conn, $userId);
    return $card;
}

// Bookings this player can rate others in now: confirmed, over, within
// RATING_DAYS, with at least one other player.
function rateable_booking(mysqli $conn, int $bookingId, int $userId): ?array {
    $stmt = $conn->prepare(
        "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, c.name AS court_name, c.sport_type
         FROM bookings b JOIN courts c ON c.court_id = b.court_id
         WHERE b.booking_id = ? AND b.status = 'confirmed'
           AND TIMESTAMP(b.booking_date, b.end_time) <= NOW()
           AND TIMESTAMP(b.booking_date, b.end_time) > NOW() - INTERVAL " . RATING_DAYS . " DAY"
    );
    $stmt->bind_param("i", $bookingId);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    if (!$b) return null;
    $players = booking_players($conn, $bookingId);
    if (!in_array($userId, $players, true) || count($players) < 2) return null;
    $b['players'] = array_values(array_diff($players, [$userId]));
    return $b;
}

// The sports a player ticked on their card form, in the site's order.
function player_picked_sports(array $post): array {
    return array_values(array_intersect(SPORTS, (array)($post['sports'] ?? [])));
}
