<?php
// ============================================================
//  feature_tests.php — the decisions behind the features added after group
//  booking, that need no database: time-based prices, weekly bookings,
//  player cards, ratings and points, finding a player nearby, tournaments.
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

echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
