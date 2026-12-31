<?php
// ============================================================
//  config/features.php — the numbers nobody has decided yet, for the
//  features after group booking. Every one is a setting: change it in the
//  environment (WAGTI_...) without touching code. The defaults below are
//  starting points, not decisions; README.md lists them for sign-off.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// Read a whole number from the environment, kept between $min and $max.
function feature_int(string $env, int $default, int $min, int $max): int {
    $v = getenv($env);
    return ($v === false || $v === '' || !is_numeric($v)) ? $default : max($min, min($max, (int)$v));
}

// --- fixed weekly booking (الحجز الثابت) -------------------------------
// How many weeks one weekly booking can cover at most (also capped by how far
// ahead anything can be booked, MAX_BOOKING_DAYS_AHEAD).
define('WEEKLY_MAX_WEEKS', feature_int('WAGTI_WEEKLY_MAX_WEEKS', 12, 2, 52));

// --- player cards and «ناقصنا لاعب» -------------------------------------
// "Nearby": how far a player's district may be from the court, in km,
// measured between district centres (config/districts.php).
define('NEARBY_KM', feature_int('WAGTI_NEARBY_KM', 10, 1, 100));
// How many players one request may invite at a time.
define('INVITES_PER_REQUEST', feature_int('WAGTI_INVITES_PER_REQUEST', 5, 1, 50));

// --- ratings -----------------------------------------------------------
// How many days after a match its players can rate each other.
define('RATING_DAYS', feature_int('WAGTI_RATING_DAYS', 7, 1, 60));
// A card shows its average rating only once this many people have rated
// the player, so a single rating can't be traced to whoever gave it.
define('RATING_MIN_SHOWN', feature_int('WAGTI_RATING_MIN_SHOWN', 3, 1, 50));

// --- points ------------------------------------------------------------
// Points a player earns for each match they played (paid for, and its time
// has passed), whichever team they were in.
define('POINTS_PER_MATCH', feature_int('WAGTI_POINTS_PER_MATCH', 10, 0, 1000));
// What one point is worth, in halalas (10 = 0.10 SAR, so 100 points = 10 SAR).
define('POINT_VALUE_HALALAS', feature_int('WAGTI_POINT_VALUE_HALALAS', 10, 1, 10000));
// The most of one player's own share that points may pay for, in percent.
define('POINTS_MAX_SHARE_PERCENT', feature_int('WAGTI_POINTS_MAX_PERCENT', 50, 1, 100));
// Who pays for a points discount. The court is always paid its full price:
// the discount is recorded on the share as paid by 'wagti' or by the 'owner'.
$by = getenv('WAGTI_POINTS_PAID_BY') ?: 'wagti';
define('POINTS_DISCOUNT_PAID_BY', in_array($by, ['wagti', 'owner'], true) ? $by : 'wagti');
unset($by);

// --- tournaments -------------------------------------------------------
define('TOURNAMENT_MAX_TEAMS', feature_int('WAGTI_TOURNAMENT_MAX_TEAMS', 16, 2, 64));

// --- refund policy (decided; kept as settings so they can be tuned) ------
// Cancel this many hours or more before the time: full refund. Later: the
// late percentage, and the rest once someone else books that time.
define('REFUND_FULL_HOURS', feature_int('WAGTI_REFUND_FULL_HOURS', 24, 1, 720));
define('REFUND_LATE_PERCENT', feature_int('WAGTI_REFUND_LATE_PERCENT', 50, 0, 100));
// One free move instead of cancelling, up to this many hours before the time.
define('FREE_MOVES', feature_int('WAGTI_FREE_MOVES', 1, 0, 10));
define('MOVE_UNTIL_HOURS', feature_int('WAGTI_MOVE_UNTIL_HOURS', 6, 0, 720));
// When the court cancels: a full refund, plus this much off the next booking.
define('COURT_CANCEL_CREDIT_PERCENT', feature_int('WAGTI_COURT_CREDIT_PERCENT', 10, 0, 100));

// Refunded once, after the time has passed: everything if someone else booked
// the time, the late percentage if not (avoids two partial refunds on one
// payment). 0 = half straight away, the other half when someone else books.
define('REFUND_LATE_ONCE', feature_int('WAGTI_REFUND_LATE_ONCE', 1, 0, 1) === 1);
// How long the court-cancel discount can be used, in days.
define('COURT_CREDIT_DAYS', feature_int('WAGTI_COURT_CREDIT_DAYS', 90, 1, 3650));

// --- extras with a booking --------------------------------------------
// What a court can offer with a booking. A fixed list, so the site can name
// each one in Arabic and English; the owner picks which, and the price.
const EXTRA_KINDS = [
    'padel_racket'  => 'Padel racket',
    'tennis_racket' => 'Tennis racket',
    'balls'         => 'Balls',
    'water'         => 'Water',
    'towel'         => 'Towel',
    'bibs'          => 'Team bibs',
];

// --- the owner numbers page -------------------------------------------
// "Usually empty": booked in fewer than NUMBERS_EMPTY_PERCENT of the last
// NUMBERS_WEEKS weeks, looked at between these hours of the day.
define('NUMBERS_WEEKS', feature_int('WAGTI_NUMBERS_WEEKS', 8, 2, 52));
define('NUMBERS_EMPTY_PERCENT', feature_int('WAGTI_NUMBERS_EMPTY_PERCENT', 25, 1, 100));
define('NUMBERS_DAY_FROM', feature_int('WAGTI_NUMBERS_DAY_FROM', 6, 0, 23));
// Up to 30: past 24 looks into the small hours (28 = until 4 AM), for courts open late.
define('NUMBERS_DAY_TO', feature_int('WAGTI_NUMBERS_DAY_TO', 24, 1, 30));

// --- the player card --------------------------------------------------
// A photo can be at most this big as uploaded (php.ini's upload_max_filesize
// must allow it too; XAMPP's default is 2M), and is kept as a square JPEG of
// PHOTO_SIZE pixels.
define('PHOTO_MAX_BYTES', feature_int('WAGTI_PHOTO_MAX_KB', 2048, 100, 10240) * 1024);
define('PHOTO_SIZE', feature_int('WAGTI_PHOTO_SIZE', 480, 160, 1024));
// The line about yourself, at most this many characters.
const CARD_BIO_MAX = 120;

// --- open matches by level, the district ranking ------------------------
// Who may join an open match: a level (1-99) within this many points of the
// organiser's. A player's level in a sport is their overall number there
// (from ratings), or, until they have enough ratings, the level on their card.
define('OPEN_MATCH_BAND', feature_int('WAGTI_OPEN_MATCH_BAND', 12, 3, 50));
// The level a card's own level counts as, for a player without enough ratings.
const LEVEL_FROM_CARD = ['beginner' => 40, 'intermediate' => 60, 'advanced' => 80];
// How many players a district ranking lists.
define('RANKING_SIZE', feature_int('WAGTI_RANKING_SIZE', 20, 5, 100));

// --- friends, teams, team challenges ------------------------------------
// Players per team (padel and tennis doubles need 2; football 5-a-side and up).
define('TEAM_MIN_MEMBERS', feature_int('WAGTI_TEAM_MIN', 2, 1, 11));
// Both teams book a challenge as one group booking (at most GROUP_MAX_PLAYERS, 20).
define('TEAM_MAX_MEMBERS', feature_int('WAGTI_TEAM_MAX', 10, 2, 10));
// Teams per player, and friends shown at once.
define('TEAMS_PER_PLAYER', feature_int('WAGTI_TEAMS_PER_PLAYER', 5, 1, 20));
// Points in the team ranking.
const TEAM_POINTS = ['win' => 3, 'draw' => 1, 'loss' => 0];
const REPORT_REASONS = ['abuse' => 'Rude or abusive', 'no_show' => 'Did not show up', 'fake' => 'Fake account', 'unsafe' => 'Unsafe behaviour', 'other' => 'Something else'];

// --- monthly district tournaments, results, titles --------------------------
// A monthly tournament has at most this many teams (every team plays every other once).
define('LEAGUE_MAX_TEAMS', feature_int('WAGTI_LEAGUE_MAX_TEAMS', 8, 2, 12));
// Match lengths an owner can pick, in minutes.
const LEAGUE_MATCH_MINUTES = [30, 45, 60, 90, 120];
// Days both captains have after a match to give the same score; after that it
// counts for no one.
define('RESULT_AGREE_DAYS', feature_int('WAGTI_RESULT_AGREE_DAYS', 7, 1, 30));
// The highest score one side can give (basketball points fit).
const SCORE_MAX = 300;
// «Never misses a match»: at least this many games in TITLE_RELIABLE_DAYS,
// and not one of them missed.
define('TITLE_RELIABLE_GAMES', feature_int('WAGTI_TITLE_RELIABLE_GAMES', 6, 1, 50));
define('TITLE_RELIABLE_DAYS', feature_int('WAGTI_TITLE_RELIABLE_DAYS', 60, 7, 365));
// «Played the most»: the most games in the district last month, at least this many.
define('TITLE_ACTIVE_MIN', feature_int('WAGTI_TITLE_ACTIVE_MIN', 4, 1, 50));
