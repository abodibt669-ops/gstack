<?php
// ============================================================
//  feature_tests.php — the decisions behind the features added after group
//  booking, that need no database: time-based prices, weekly bookings,
//  player cards, ratings and points, finding a player nearby, tournaments,
//  the refund policy.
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

echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
