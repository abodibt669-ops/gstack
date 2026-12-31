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
//  overall number and six skill numbers (once enough people rated) and how
//  many rated, matches played, points; and only if the player chose to show
//  each: their photo, preferred foot or hand, and a line about themselves.
//  Never: surname, age, phone, email, or who gave which score.
//
//  The card's numbers come from the people who played with the player, never
//  from what the player types: after a match they rate each other on six
//  skills of that sport (PLAYER_SKILLS, 1-5 each, rate.php). A skill number is
//  that skill's average on a 1-99 scale; the overall number is the average of
//  the six. Until RATING_MIN_SHOWN people have rated the player in a sport,
//  the card says "New player" for it, with no numbers.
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

// The short position shown beside the overall number.
const PLAYER_POSITION_SHORT = [
    'goalkeeper' => 'GK', 'defender' => 'DEF', 'midfielder' => 'MID', 'striker' => 'ST',
    'left' => 'LEFT', 'right' => 'RIGHT', 'either' => 'BOTH',
    'guard' => 'GRD', 'forward' => 'FWD', 'center' => 'CTR',
    'setter' => 'SET', 'hitter' => 'HIT', 'blocker' => 'BLK', 'libero' => 'LIB',
    'singles' => 'SGL', 'doubles' => 'DBL',
];
const PLAYER_SIDES = ['right' => 'Right', 'left' => 'Left', 'both' => 'Both'];
// Six skills per sport, rated after each match by the people who played.
const PLAYER_SKILLS = [
    'Football'   => ['pace' => 'Pace', 'shooting' => 'Shooting', 'passing' => 'Passing', 'dribbling' => 'Dribbling', 'defending' => 'Defending', 'physical' => 'Physical'],
    'Padel'      => ['serve' => 'Serve', 'volley' => 'Volley', 'smash' => 'Smash', 'wall' => 'Wall play', 'positioning' => 'Positioning', 'stamina' => 'Stamina'],
    'Basketball' => ['scoring' => 'Scoring', 'passing' => 'Passing', 'dribbling' => 'Dribbling', 'defending' => 'Defending', 'rebounding' => 'Rebounding', 'athleticism' => 'Athleticism'],
    'Volleyball' => ['serve' => 'Serve', 'reception' => 'Reception', 'setting' => 'Setting', 'attack' => 'Attack', 'block' => 'Block', 'defending' => 'Defending'],
    'Tennis'     => ['serve' => 'Serve', 'forehand' => 'Forehand', 'backhand' => 'Backhand', 'volley' => 'Volley', 'movement' => 'Movement', 'consistency' => 'Consistency'],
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
                p.user_id IS NOT NULL AS has_card, " . card_details_cols() . ", " . ranking_col() . " AS show_in_ranking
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
    // Skills per sport: the sports on the card, and any it was rated in.
    $card['skills'] = [];
    foreach (array_unique(array_merge(array_column($card['sports'], 'sport'), player_rated_sports($conn, $userId))) as $sp) {
        $sk = player_skills($conn, $userId, $sp);
        $sk['overall'] = card_overall($sk['values'], $sk['raters']);
        $card['skills'][$sp] = $sk;
    }
    // The card leads with the first sport picked, or else the one most rated.
    $card['main_sport'] = $card['sports'][0]['sport'] ?? (array_key_first($card['skills']) ?: null);
    return $card;
}

function player_rated_sports(mysqli $conn, int $userId): array {
    if (!skills_ready($conn)) return [];
    $s = $conn->prepare("SELECT sport FROM player_skill_ratings WHERE rated_id = ? GROUP BY sport ORDER BY COUNT(DISTINCT rater_id) DESC");
    $s->bind_param("i", $userId);
    $s->execute();
    return array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'sport');
}

// ---------------------------------------------------------------
//  The fuller card (migrations/014_player_card_details.sql)
// ---------------------------------------------------------------

function card_details_ready(mysqli $conn): bool {
    return schema_ready($conn, '014_player_card_details.sql', ['player_profiles.photo', 'player_profiles.show_bio']);
}

// The fuller card's columns for player_card()'s SELECT, or NULLs before 014.
function card_details_cols(): string {
    global $conn;
    return ($conn instanceof mysqli && card_details_ready($conn))
        ? 'p.photo, p.preferred_side, p.bio, COALESCE(p.show_photo, 0) AS show_photo,
           COALESCE(p.show_side, 1) AS show_side, COALESCE(p.show_bio, 1) AS show_bio'
        : 'NULL AS photo, NULL AS preferred_side, NULL AS bio, 0 AS show_photo, 0 AS show_side, 0 AS show_bio';
}

// A skill's number on the card: its average score (1-5) on a 1-99 scale
// (5 is 99, 4 is 79, 3 is 59, 1 is 20).
function skill_value(float $avg): int {
    return max(1, min(99, (int)round($avg / 5 * 99)));
}

// The overall number: the average of the six skill numbers, or null for a
// new player (fewer than RATING_MIN_SHOWN people rated them in that sport).
function card_overall(array $values, int $raters): ?int {
    if ($raters < RATING_MIN_SHOWN || count($values) === 0) return null;
    return (int)round(array_sum($values) / count($values));
}

function skills_ready(mysqli $conn): bool {
    return schema_ready($conn, '015_player_skills.sql', ['player_skill_ratings']);
}

// One player's skills in one sport: ['raters' => n, 'values' => [skill => 1-99]]
// ('values' empty for a new player).
function player_skills(mysqli $conn, int $userId, string $sport): array {
    if (!isset(PLAYER_SKILLS[$sport]) || !skills_ready($conn)) return ['raters' => 0, 'values' => []];
    $s = $conn->prepare("SELECT skill, AVG(score) AS avg, COUNT(DISTINCT rater_id) AS n FROM player_skill_ratings
                         WHERE rated_id = ? AND sport = ? GROUP BY skill");
    $s->bind_param("is", $userId, $sport);
    $s->execute();
    $rows = array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), null, 'skill');
    $r = $conn->prepare("SELECT COUNT(DISTINCT rater_id) AS n FROM player_skill_ratings WHERE rated_id = ? AND sport = ?");
    $r->bind_param("is", $userId, $sport);
    $r->execute();
    $raters = (int)$r->get_result()->fetch_assoc()['n'];
    $values = [];
    if ($raters >= RATING_MIN_SHOWN) {
        foreach (PLAYER_SKILLS[$sport] as $k => $label) {
            if (isset($rows[$k])) $values[$k] = skill_value((float)$rows[$k]['avg']);
        }
    }
    return ['raters' => $raters, 'values' => $values];
}

// The line about yourself: one line, no control characters, at most CARD_BIO_MAX.
function card_bio(string $raw): ?string {
    $t = trim(preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $raw) ?? '');
    $t = preg_replace('/\s+/u', ' ', $t);
    return $t === '' ? null : mb_substr($t, 0, CARD_BIO_MAX);
}

// Who sees what: the player sees everything on their own card; anyone else
// only what the player chose to show.
function card_visible(array $card, string $what, bool $own): bool {
    return $own || (int)($card['show_' . $what] ?? 0) === 1;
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

// player_profiles.show_in_ranking for a SELECT, or 0 before migration 016.
function ranking_col(): string {
    global $conn;
    return ($conn instanceof mysqli && schema_ready($conn, '016_open_matches_and_ranking.sql', ['player_profiles.show_in_ranking']))
        ? 'COALESCE(p.show_in_ranking, 0)' : '0';
}
