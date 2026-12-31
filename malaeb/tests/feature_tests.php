<?php
// ============================================================
//  feature_tests.php — the decisions behind the features added after group
//  booking, that need no database: time-based prices, weekly bookings,
//  player cards, ratings and points, finding a player nearby, tournaments,
//  the refund policy, extras with a booking, the owner numbers page.
//
//  Run it from the malaeb folder:   php tests/feature_tests.php
// ============================================================

define('MALAEB', true);
require_once __DIR__ . '/../config/payments.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/template.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/schema.php';
require_once __DIR__ . '/../includes/prices.php';
require_once __DIR__ . '/../includes/groups.php';

$passed = 0;
$failed = 0;
function check(string $what, $expected, $actual): void {
    global $passed, $failed;
    if ($expected === $actual) { $passed++; echo "  ok   {$what}\n"; return; }
    $failed++;
    echo "  FAIL {$what}\n";
    echo "         expected: " . var_export($expected, true) . "\n";
    echo "         actual:   " . var_export($actual, true) . "\n";
}

// ---------------------------------------------------------------
echo "\nTime-based prices (includes/prices.php)\n";
// ---------------------------------------------------------------
// 2027-01-10 is a Sunday, 2027-01-15 a Friday.
$quiet = [['days' => 'sun,mon,tue,wed,thu', 'start_time' => '06:00:00', 'end_time' => '16:00:00', 'price_per_hour' => '120.00']];
check('no rules: the court price', 360.0, price_for_slot(180, [], '2027-01-10', '18:00', '20:00'));
check('inside quiet hours: the cheaper price', 240.0, price_for_slot(180, $quiet, '2027-01-10', '10:00', '12:00'));
check('a slot across the edge: 30 min at 120, 30 min at 180', 150.0, price_for_slot(180, $quiet, '2027-01-10', '15:30', '16:30'));
check('other days keep the court price', 180.0, price_for_slot(180, $quiet, '2027-01-15', '10:00', '11:00'));
$two = array_merge($quiet, [['days' => 'sun', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'price_per_hour' => '90.00']]);
check('two rules over the same hour: the lower one', 90.0, price_for_slot(180, $two, '2027-01-10', '08:00', '09:00'));
check('day labels follow the week', 'Sun · Mon · Tue · Wed · Thu', price_days_label('thu,sun,tue,mon,wed'));
check('all seven days read as every day', 'Every day', price_days_label('sun,mon,tue,wed,thu,fri,sat'));

// ---------------------------------------------------------------
echo "\nFixed weekly booking (includes/series.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../config/features.php';
require_once __DIR__ . '/../includes/series.php';
check('every week for 4 weeks: the same weekday', ['2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31'], series_dates('2027-01-10', 4, '2027-12-31'));
check('never past the last date that can be booked', ['2027-01-10', '2027-01-17'], series_dates('2027-01-10', 4, '2027-01-20'));
check('a weekly booking covers 12 weeks at most by default', 12, WEEKLY_MAX_WEEKS);
check('the choices offered: 4, 8 and 12 weeks', [4, 8, 12], series_week_choices());

// ---------------------------------------------------------------
echo "\nPlayer cards, ratings and points (includes/players.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/players.php';
check('a court\'s district is read from its location', ['Al Nakheel', 'Diplomatic Quarter', null],
    [district_of('Al Nakheel District, Riyadh'), district_of('Diplomatic Quarter, Riyadh'), district_of('Somewhere else')]);
$km = district_km('Al Olaya', 'Al Nakheel');
check('Al Olaya to Al Nakheel is about 7 km: nearby at the default 10 km', true, $km > 5 && $km < 9 && $km <= NEARBY_KM);
check('Al Narjis to Al Malaz is not nearby', true, district_km('Al Narjis', 'Al Malaz') > NEARBY_KM);
check('an unknown district has no distance', null, district_km('Al Olaya', 'Atlantis'));
check('defaults: 10 points a match, a point is 0.10 SAR, half a share at most, paid by Wagti',
    [10, 10, 50, 'wagti', 10, 3], [POINTS_PER_MATCH, POINT_VALUE_HALALAS, POINTS_MAX_SHARE_PERCENT, POINTS_DISCOUNT_PAID_BY, NEARBY_KM, RATING_MIN_SHOWN]);
check('100 points on a 60 SAR share: all 100 used, 10 SAR off', [100, 1000], points_discount(100, 6000));
check('1000 points on a 60 SAR share: capped at half the share (30 SAR)', [300, 3000], points_discount(1000, 6000));
check('no points, no discount', [0, 0], points_discount(0, 6000));
check('stars round to the nearest whole star', ['★★★★☆', '★★★☆☆'], [stars_text(4.4), stars_text(2.6)]);
check('every sport has positions to choose from', SPORTS, array_keys(PLAYER_POSITIONS));
check('the card form keeps only the sports picked, in the site order, and nothing unknown',
    ['Padel', 'Tennis'], player_picked_sports(['sports' => ['Tennis', 'Chess', 'Padel']]));
check('no sports picked: none on the card', [], player_picked_sports([]));

// ---------------------------------------------------------------
echo "\nTournaments (includes/tournaments.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/tournaments.php';
check('places left: paid and being paid both count', [5, 0, 0], [tournament_spots_left(8, 2, 1), tournament_spots_left(8, 8, 0), tournament_spots_left(8, 7, 3)]);
$t = ['status' => 'open', 'register_by' => '2027-01-10 20:00:00'];
check('registration is open until it closes, then not', [true, false, false],
    [tournament_open($t, new DateTimeImmutable('2027-01-10 19:59')), tournament_open($t, new DateTimeImmutable('2027-01-10 20:00')),
     tournament_open(['status' => 'cancelled'] + $t, new DateTimeImmutable('2027-01-01'))]);
check('a tournament has at most 16 teams by default', 16, TOURNAMENT_MAX_TEAMS);
check('after logging in, a player can be brought back to a tournament page too', [true, false],
    [return_to_ok('tournament.php?id=12'), return_to_ok('tournament.php?id=12&x=//evil')]);
check('a visitor sent to log in from a court, a team or a player card comes back to it, and nowhere else',
    [true, true, true, true, false, false, false, false],
    [return_to_ok('booking.php?court_id=3'), return_to_ok('team.php?id=4'), return_to_ok('player.php?id=7'), return_to_ok('my_bookings.php'),
     return_to_ok('booking.php?court_id=3&next=https://evil.example'), return_to_ok('//evil.example/booking.php?court_id=3'),
     return_to_ok('admin/dashboard.php'), return_to_ok('pay.php?booking_id=1')]);

// ---------------------------------------------------------------
echo "\nThe refund policy (includes/refunds.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/refunds.php';
$at = fn(string $t) => new DateTimeImmutable($t);
$game = $at('2027-01-10 20:00');
check('defaults: 24h for a full refund, half later, one free move until 6h before, 10% after a court cancels',
    [24, 50, 1, 6, 10], [REFUND_FULL_HOURS, REFUND_LATE_PERCENT, FREE_MOVES, MOVE_UNTIL_HOURS, COURT_CANCEL_CREDIT_PERCENT]);
check('cancel 2 days ahead: everything back', [18000, 'early'], refund_for_cancel(18000, $at('2027-01-08 20:00'), $game));
check('cancel exactly 24 hours ahead: still everything back', [18000, 'early'], refund_for_cancel(18000, $at('2027-01-09 20:00'), $game));
check('cancel a minute later: half back', [9000, 'late'], refund_for_cancel(18000, $at('2027-01-09 20:01'), $game));
check('half of an odd number of halalas rounds down (the other half has the extra halala)', [4500, 'late'], refund_for_cancel(9001, $at('2027-01-10 10:00'), $game));
check('a move is free up to 6 hours before', [true, true, false], [can_move(0, $at('2027-01-08 09:00'), $game), can_move(0, $at('2027-01-10 14:00'), $game), can_move(0, $at('2027-01-10 14:01'), $game)]);
check('one free move: not a second one', false, can_move(1, $at('2027-01-01 09:00'), $game));
check('the deadlines shown before payment', ['2027-01-09 20:00', '2027-01-10 14:00'], array_map(fn($d) => $d->format('Y-m-d H:i'), refund_deadlines($game)));

check('defaults: refunded once after the time, the 10% lasts 90 days', [true, 90], [REFUND_LATE_ONCE, COURT_CREDIT_DAYS]);
check('late cancel, nobody books it: half of the court price', 6000, late_refund_amount(12000, 0, 0, 2));
check('late cancel, someone books all of it: everything', 12000, late_refund_amount(12000, 0, 2, 2));
check('late cancel, someone books half of it: half, plus the rest for that half', 9000, late_refund_amount(12000, 0, 2, 4));
check('extras come back in full on a late cancel (100 court + 20 extras: 50 + 20)', [7000, 'late'], refund_for_cancel(12000, $at('2027-01-10 10:00'), $game, 2000));
check('... and after the time: 50 + 20 if nobody books it', 7000, late_refund_amount(12000, 2000, 0, 2));

// ---------------------------------------------------------------
echo "\nExtras with a booking (includes/extras.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/extras.php';
$offer = [['extra_id' => 1, 'kind' => 'padel_racket', 'price' => '15.00', 'max_qty' => 4], ['extra_id' => 2, 'kind' => 'water', 'price' => '3.50', 'max_qty' => 10]];
$picked = extras_from_post($offer, ['extra_1' => '2', 'extra_2' => '3', 'extra_9' => '5']);
check('only what the court offers is taken', [1, 2], array_column($picked, 'extra_id'));
check('two rackets and three waters: 40.50 SAR', 40.5, extras_total($picked));
check('never more than the most per booking', 4, extras_from_post($offer, ['extra_1' => '99'])[0]['quantity']);
check('nothing picked, nothing added', [[], 0.0], [extras_from_post($offer, ['extra_1' => '0', 'extra_2' => '-3']), extras_total([])]);
check('six kinds an owner can offer', 6, count(EXTRA_KINDS));

// ---------------------------------------------------------------
echo "\nThe owner numbers page (includes/numbers.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/numbers.php';
check('a week runs Sunday to Saturday', ['2027-01-10', '2027-01-16'], array_map(fn($x) => $x->format('Y-m-d'), numbers_week($at('2027-01-13 15:00'))));
check('... and a Sunday starts its own week', '2027-01-10', numbers_week($at('2027-01-10 01:00'))[0]->format('Y-m-d'));
$counts = [0 => [1080 => 8, 1110 => 8, 1140 => 1]];   // Sundays: 18:00-19:00 always booked, 19:00-19:30 once in 8 weeks
$r = numbers_empty_ranges($counts, 8, 16, 21, 25);
check('Sunday 16:00-21:00: empty except 18:00-19:00', [[960, 1080], [1140, 1260]], $r[0]);
check('a day with no bookings at all is empty the whole window', [[960, 1260]], $r[1]);
check('booked in 2 of 8 weeks (25%) is not "usually empty"; the half hour after it is', [[630, 660]], numbers_empty_ranges([3 => [600 => 2]], 8, 10, 11, 25)[3]);
check('hours read as 12 or 7.5', ['12', '7.5'], [numbers_h(12.0), numbers_h(7.5)]);

// ---------------------------------------------------------------
echo "\nThe player card: six skills, overall number, photo (includes/players.php, includes/photos.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/photos.php';
check('a skill number is its average score on a 1-99 scale', [99, 79, 59, 20, 69], [skill_value(5), skill_value(4), skill_value(3), skill_value(1), skill_value(3.5)]);
check('the overall number is the average of the six skills', 80, card_overall(['pace' => 90, 'shooting' => 85, 'passing' => 80, 'dribbling' => 78, 'defending' => 70, 'physical' => 77], 3));
check('a new player has no number until 3 people have rated them in that sport', [null, null],
    [card_overall(['pace' => 99, 'shooting' => 99], 2), card_overall([], 5)]);
check('six skills for every sport, football as pace, shooting, passing, dribbling, defending, physical',
    [true, ['pace', 'shooting', 'passing', 'dribbling', 'defending', 'physical']],
    [array_keys(PLAYER_SKILLS) === SPORTS && count(array_filter(PLAYER_SKILLS, fn($x) => count($x) === 6)) === 5, array_keys(PLAYER_SKILLS['Football'])]);
check('the card keeps no age', [false, false], [function_exists('card_age'), defined('CARD_AGE_MIN')]);
check('the line about me: one line, no hidden direction marks, at most 120 characters', ['Weekend games, goal too', 120, null],
    [card_bio("  Weekend games,\n goal\u{202E} too  "), mb_strlen(card_bio(str_repeat('a', 300))), card_bio("  \n ")]);
check('others see the photo only if the player chose to; the player always does', [false, true, true],
    [card_visible(['show_photo' => 0], 'photo', false), card_visible(['show_photo' => 0], 'photo', true), card_visible(['show_bio' => 1], 'bio', false)]);

$tmp = sys_get_temp_dir() . '/wagti_photo_test_' . getmypid();
$img = imagecreatetruecolor(900, 600); imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
ob_start(); imagejpeg($img, null, 90); $jpeg = ob_get_clean();
// A photo carrying EXIF with a GPS position and a comment, as a phone's would.
$exif = "Exif\0\0II*\0\x08\0\0\0\0\0GPSLatitude 24.7136 GPSLongitude 46.6753";
$com  = 'Taken at 24.7136,46.6753';
$withGps = "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . "\xFF\xFE" . pack('n', strlen($com) + 2) . $com . substr($jpeg, 2);
file_put_contents($tmp, $withGps);
$r = photo_process($tmp);
$size = $r['ok'] ? getimagesizefromstring($r['jpeg']) : [0, 0];
check('a phone photo is accepted, cropped square to 480 and re-encoded as JPEG', [true, 480, 480, 'image/jpeg'],
    [$r['ok'], $size[0], $size[1], $size['mime'] ?? '']);
check('... and none of its location or other metadata survives', [false, false, false, false],
    [str_contains($r['jpeg'] ?? '', 'Exif'), str_contains($r['jpeg'] ?? '', 'GPS'), str_contains($r['jpeg'] ?? '', '24.7136'), str_contains($r['jpeg'] ?? '', 'Taken at')]);
file_put_contents($tmp, "<?php echo 'hello'; ?> not a picture");
check('a file that is not a picture is refused, whatever its name', false, photo_process($tmp)['ok']);
$small = imagecreatetruecolor(40, 40); ob_start(); imagepng($small); file_put_contents($tmp, ob_get_clean());
check('a tiny picture is refused', false, photo_process($tmp)['ok']);
file_put_contents($tmp, $withGps . str_repeat("\0", PHOTO_MAX_BYTES));
check('a file over the size limit is refused before it is opened', false, photo_process($tmp)['ok']);
$png = imagecreatetruecolor(300, 200); ob_start(); imagepng($png); file_put_contents($tmp, ob_get_clean());
check('a PNG is accepted and kept as a JPEG', [true, 'image/jpeg'], [photo_process($tmp)['ok'], getimagesizefromstring(photo_process($tmp)['jpeg'])['mime']]);
@unlink($tmp);
check('stored photo names can only be our own random ones', [null, null, true],
    [photo_path('../../config/db.php'), photo_path('abc.jpg'), photo_path(str_repeat('a', 32) . '.jpg') !== null]);

// ---------------------------------------------------------------
echo "\nOpen matches by level, the district ranking (includes/matches.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/matches.php';
check('a player may join when their level is within 12 of the match', [true, true, false, false],
    [level_close(70, 70), level_close(58, 70), level_close(57, 70), level_close(85, 70)]);
check('the levels a match takes, kept within 1-99', [[58, 82], [1, 17], [83, 99]], [level_range(70), level_range(5), level_range(95)]);
check('a new player counts at the level on their card', [40, 60, 80], array_values(LEVEL_FROM_CARD));
check('... so a beginner (40) cannot join a match at 80, but an advanced player can', [false, true], [level_close(40, 80), level_close(80, 80)]);
$rk = ranking_order([['first_name' => 'Badr', 'overall' => 81, 'raters' => 4], ['first_name' => 'Ali', 'overall' => 88, 'raters' => 3],
                     ['first_name' => 'Fahad', 'overall' => 81, 'raters' => 6], ['first_name' => 'Omar', 'overall' => 70, 'raters' => 9]]);
check('the ranking: best overall first, more ratings breaks a tie, equal numbers share a place',
    [['Ali', 1], ['Fahad', 2], ['Badr', 2], ['Omar', 4]], array_map(fn($r) => [$r['first_name'], $r['place']], $rk));

// ---------------------------------------------------------------
echo "\nFriends, teams, team challenges (includes/social.php, includes/teams.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/social.php';
require_once __DIR__ . '/../includes/teams.php';
check('a result counts only when both captains say the same', ['home', 'draw', 'disputed', 'pending', 'pending'],
    [challenge_result('home', 'home'), challenge_result('draw', 'draw'), challenge_result('home', 'away'), challenge_result('home', null), challenge_result(null, null)]);
check('a team\'s level is its players\' average, ignoring players with none', [70, null], [team_level([80, 60, null]), team_level([null])]);
check('team points: 3 a win, 1 a draw, 0 a loss', [3, 1, 0], array_values(TEAM_POINTS));
$tr = team_order([['name' => 'Hawks', 'points' => 6, 'wins' => 2, 'level' => 70], ['name' => 'Owls', 'points' => 6, 'wins' => 1, 'level' => 75],
                  ['name' => 'Lions', 'points' => 9, 'wins' => 3, 'level' => 60], ['name' => 'Bees', 'points' => 6, 'wins' => 2, 'level' => 72]]);
check('the team ranking: points, then wins, then level; same points and wins share a place',
    [['Lions', 1], ['Bees', 2], ['Hawks', 2], ['Owls', 4]], array_map(fn($r) => [$r['name'], $r['place']], $tr));
check('a friendship is one row per pair, lower id first', [[3, 7], [3, 7]], [friend_pair(7, 3), friend_pair(3, 7)]);
check('both teams fit one group booking', true, TEAM_MAX_MEMBERS * 2 <= GROUP_MAX_PLAYERS);
check('six skills and team play for every sport, padel and basketball too', [6, 6, 6, 6, 6], array_map('count', array_values(PLAYER_SKILLS)));

// ---------------------------------------------------------------
echo "\nMonthly tournaments, results both sides confirm, titles (includes/leagues.php, includes/titles.php)\n";
// ---------------------------------------------------------------
require_once __DIR__ . '/../includes/leagues.php';
require_once __DIR__ . '/../includes/titles.php';
check('a score counts only when both captains give the same one', ['state' => 'agreed', 'home' => 3, 'away' => 1, 'result' => 'home'], score_state([3, 1], [3, 1]));
check('different scores: disputed, nothing counts', ['disputed', null], [score_state([3, 1], [1, 3])['state'], score_state([3, 1], [1, 3])['result']]);
check('one captain only: still waiting', ['pending', 'pending'], [score_state([2, 2], null)['state'], score_state(null, null)['state']]);
check('a level score is a draw', 'draw', score_state([2, 2], [2, 2])['result']);
check('scores: whole numbers 0 to SCORE_MAX only', [0, 12, null, null, null], [valid_score('0'), valid_score('12'), valid_score('-1'), valid_score('2.5'), valid_score((string)(SCORE_MAX + 1))]);
$pairs = function (array $ids) { $all = []; foreach (round_robin($ids) as $r) foreach ($r as [$a, $b]) { $k = [min($a, $b), max($a, $b)]; $all[] = implode('-', $k); } sort($all); return $all; };
check('every team plays every other once (4 teams: 3 rounds, 6 matches)', [3, ['1-2', '1-3', '1-4', '2-3', '2-4', '3-4']], [count(round_robin([1, 2, 3, 4])), $pairs([1, 2, 3, 4])]);
check('an odd number of teams: one rests each round (5 teams: 5 rounds, 10 matches)', [5, 10, true],
    [count(round_robin([1, 2, 3, 4, 5])), count($pairs([1, 2, 3, 4, 5])), count(array_unique($pairs([1, 2, 3, 4, 5]))) === 10]);
$noDouble = true; foreach (round_robin([1, 2, 3, 4, 5, 6]) as $r) { $seen = array_merge(...$r); if (count($seen) !== count(array_unique($seen))) $noDouble = false; }
check('no team plays twice on one night', true, $noDouble);
check('nights in a month: the chosen week days after registration closes', ['2027-02-04', '2027-02-11', '2027-02-18', '2027-02-25'],
    month_nights('2027-02', [4], new DateTimeImmutable('2027-01-20 12:00'), '18:00:00'));
check('a night that starts after registration closes still counts', ['2027-02-11', '2027-02-18', '2027-02-25'], month_nights('2027-02', [4], new DateTimeImmutable('2027-02-04 18:00'), '18:00:00'));
check('slots in a night: 18:00 to 21:30, 60 minutes -> 3', [['18:00:00', '19:00:00'], ['19:00:00', '20:00:00'], ['20:00:00', '21:00:00']], night_slots('18:00:00', '21:30:00', 60));
check('capacity: 6 teams need 5 nights of 3 matches; 5 teams need 5 nights of 2', [[5, 3], [5, 2]], [league_capacity(6), league_capacity(5)]);
$plan = league_plan([11, 12, 13, 14], ['2027-02-04', '2027-02-11', '2027-02-18', '2027-02-25'], '18:00:00', '20:00:00', 60);
check('the plan: a round a night, matches one after another, the extra night unused', [6, ['2027-02-04', '2027-02-11', '2027-02-18'], ['18:00:00', '19:00:00']],
    [count($plan), array_values(array_unique(array_column($plan, 'date'))), array_values(array_unique(array_column($plan, 'start')))]);
check('the plan refuses what does not fit', [null, null], [league_plan([1, 2, 3, 4], ['2027-02-04', '2027-02-11'], '18:00:00', '20:00:00', 60),
                                                         league_plan([1, 2, 3, 4], ['2027-02-04', '2027-02-11', '2027-02-18'], '18:00:00', '19:00:00', 60)]);
$tbl = league_standings([1 => 'Hawks', 2 => 'Owls', 3 => 'Bees'], [
    ['home' => 1, 'away' => 2, 'home_score' => 3, 'away_score' => 1, 'result' => 'home'],
    ['home' => 2, 'away' => 3, 'home_score' => 2, 'away_score' => 2, 'result' => 'draw'],
    ['home' => 3, 'away' => 1, 'home_score' => 9, 'away_score' => 9, 'result' => null],      // not agreed: not counted
]);
check('the table: agreed results only; points, then difference', [['Hawks', 1, 3, 1], ['Bees', 1, 1, 2], ['Owls', 2, 1, 3]],
    array_map(fn($r) => [$r['name'], $r['played'], $r['points'], $r['place']], $tbl));
check('a missed game counts with two players saying so, or the only other player', [false, true, true, false], [no_show_counts(1, 5), no_show_counts(2, 5), no_show_counts(1, 1), no_show_counts(0, 1)]);
check('last month from 2027-01-10', ['2026-12-01', '2027-01-01', '2026-12'], last_month(new DateTimeImmutable('2027-01-10 15:00')));

// The back button's page above, for a page opened with nothing before it.
check('the page above each page', [null, 'index.php', 'teams.php', 'tournaments.php', 'owner/dashboard.php', 'admin/dashboard.php', 'index.php'],
    [page_parent('index.php'), page_parent('player.php'), page_parent('team.php'), page_parent('tournament.php'),
     page_parent('owner/prices.php'), page_parent('admin/edit_court.php'), page_parent('somewhere_new.php')]);

echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
