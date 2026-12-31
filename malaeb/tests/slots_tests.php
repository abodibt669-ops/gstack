<?php
// ============================================================
//  slots_tests.php — times past midnight, closed hours and the opening's
//  nearest free time: the rules that need no database (includes/slots.php,
//  the prices, the owner's numbers, a tournament's match slots).
//
//  Run it from the malaeb folder:   php tests/slots_tests.php
//
//  The flows against the database (an owner closes an hour and nobody can
//  book it; a booking from 11 PM to 1 AM; the bar's link) run in the
//  browser; see README.md.
// ============================================================

define('MALAEB', true);
date_default_timezone_set('Asia/Riyadh');
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/features.php';
require_once __DIR__ . '/../includes/prices.php';
require_once __DIR__ . '/../includes/numbers.php';
require_once __DIR__ . '/../includes/leagues.php';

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
echo "\nTimes past midnight\n";
// ---------------------------------------------------------------
check('an end after the start is the same day', '22:00:00', slot_end('20:00', '22:00'));
check('an end before the start is the next morning, stored past 24:00', '25:00:00', slot_end('23:00', '01:00'));
check('a court open until 4 AM: 22:00 to 04:00 ends at 28:00', '28:00:00', slot_end('22:00', '04:00'));
check('midnight itself is 24:00', '24:00:00', slot_end('22:00', '00:00'));
check('people see the clock: 25:00 is 01:00, 24:00 is 00:00', ['01:00', '00:00', '23:30'], [clock('25:00:00'), clock('24:00:00'), clock('23:30:00')]);
check('minutes count on past midnight', [1500, 1380], [slot_minutes('25:00:00'), slot_minutes('23:00')]);
check('back to a stored time', ['25:30:00', '09:00:00'], [slot_time(1530), slot_time(540)]);
check('the moment a time past midnight is: the next day', '2027-01-02 01:00', slot_at('2027-01-01', '25:00:00')->format('Y-m-d H:i'));
check('past midnight or not', [true, false, false], [slot_overnight('25:00:00'), slot_overnight('24:00:00'), slot_overnight('23:00:00')]);
check('11 PM to 1 AM is two hours', 2.0, slot_hours('23:00', '01:00'));
check('stored, 23:00 to 25:00 is two hours too', 2.0, slot_hours('23:00:00', '25:00:00'));
check('the times show as the clock reads: 23:00 - 01:00', ltr_isolate('23:00 - 01:00'), time_range('23:00:00', '25:00:00'));

// ---------------------------------------------------------------
echo "\nThe booking form's rules across midnight\n";
// ---------------------------------------------------------------
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
check('11 PM to 1 AM tomorrow can be booked', '', validate_slot($tomorrow, '23:00', '01:00'));
check('10 PM to 4 AM, six hours, can be booked', '', validate_slot($tomorrow, '22:00', '04:00'));
check('the same start and end is a mistake', 'End time must be after start time.', validate_slot($tomorrow, '20:00', '20:00'));
check('an end before the start that would make the booking over 8 hours is a mistake in the times',
      'End time must be after start time.', validate_slot($tomorrow, '20:00', '19:00'));
check('a day booking over 8 hours still says so', 'A single booking can be at most 8 hours.', validate_slot($tomorrow, '08:00', '18:00'));
$hourAgo = (new DateTimeImmutable('-1 hour'));
if ((int)$hourAgo->format('G') >= 1) {
    check('today, a time that has already started can\'t be booked', 'This time has already started.',
          validate_slot($hourAgo->format('Y-m-d'), $hourAgo->format('H') . ':00', (new DateTimeImmutable('+3 hours'))->format('H') . ':00'));
}

// ---------------------------------------------------------------
echo "\nPrices and quiet hours across midnight\n";
// ---------------------------------------------------------------
// 2027-01-07 is a Thursday.
$late = [['days' => 'thu', 'start_time' => '22:00:00', 'end_time' => '26:00:00', 'price_per_hour' => '60.00']];
$fri  = [['days' => 'fri', 'start_time' => '00:00:00', 'end_time' => '06:00:00', 'price_per_hour' => '50.00']];
check('no cheap hours: two hours at the court price', 200.0, price_for_slot(100, [], '2027-01-07', '23:00:00', '25:00:00'));
check("a Thursday rule from 10 PM to 2 AM covers Friday's first hours", 120.0, price_for_slot(100, $late, '2027-01-07', '23:00:00', '25:00:00'));
check("after midnight it is Friday: Friday's early rule prices that hour", 150.0, price_for_slot(100, $fri, '2027-01-07', '23:00:00', '25:00:00'));
check("a Thursday rule doesn't reach Saturday morning", 200.0, price_for_slot(100, $late, '2027-01-08', '23:00:00', '25:00:00'));
check('half hours either side of midnight: half an hour at 100, an hour at 40', 90.0, price_for_slot(100, [['days' => 'fri', 'start_time' => '00:00:00', 'end_time' => '01:00:00', 'price_per_hour' => '40.00']], '2027-01-07', '23:30:00', '25:00:00'));

// ---------------------------------------------------------------
echo "\nThe owner's numbers across midnight\n";
// ---------------------------------------------------------------
$c = numbers_counts([['booking_date' => '2027-01-07', 'start_time' => '23:00:00', 'end_time' => '25:00:00']]);
check('Thursday 11 PM to 1 AM counts on Thursday until midnight and on Friday after', [[1380, 1410], [0, 30]],
      [array_keys($c[4] ?? []), array_keys($c[5] ?? [])]);
check('a late night hour is not "usually empty" when it is booked every week', [],
      numbers_empty_ranges([5 => [0 => 8, 30 => 8], 4 => array_fill_keys(range(360, 1410, 30), 8)], 8, 6, 25, 25)[4]);
check('the clock of a late range reads past midnight as the morning', '01:00', numbers_clock(1500));

// ---------------------------------------------------------------
echo "\nA monthly tournament's nights past midnight\n";
// ---------------------------------------------------------------
check('a night from 10 PM to 1 AM holds three hour-long matches, the last past midnight',
      [['22:00:00', '23:00:00'], ['23:00:00', '24:00:00'], ['24:00:00', '25:00:00']], night_slots('22:00:00', '01:00:00', 60));
check('stored past 24:00 gives the same', 3, count(night_slots('22:00:00', '25:00:00', 60)));

// ---------------------------------------------------------------
echo "\nThe nearest free time\n";
// ---------------------------------------------------------------
$t = fn(string $s) => (new DateTimeImmutable($s))->getTimestamp();
$h = fn(?int $x) => $x === null ? null : date('Y-m-d H:i', $x);
check('nothing booked: the next half hour', '2027-01-01 20:00', $h(first_free_start($t('2027-01-01 19:41'), $t('2027-01-02 19:00'), 60, [])));
check('a booking in the way: straight after it', '2027-01-01 21:30',
      $h(first_free_start($t('2027-01-01 19:41'), $t('2027-01-02 19:00'), 60, [[$t('2027-01-01 19:30'), $t('2027-01-01 21:30')]])));
check('a gap too short for an hour is skipped', '2027-01-01 22:00',
      $h(first_free_start($t('2027-01-01 19:41'), $t('2027-01-02 19:00'), 60,
          [[$t('2027-01-01 21:30'), $t('2027-01-01 22:00')], [$t('2027-01-01 20:00'), $t('2027-01-01 21:00')]])));
check('a booking from last night past midnight still counts', '2027-01-02 01:00',
      $h(first_free_start($t('2027-01-02 00:05'), $t('2027-01-03 00:00'), 60, [[$t('2027-01-01 23:00'), $t('2027-01-02 01:00')]])));
check('closed hours count like bookings (the same list)', null,
      $h(first_free_start($t('2027-01-01 20:00'), $t('2027-01-01 23:00'), 60, [[$t('2027-01-01 20:00'), $t('2027-01-02 00:00')]])));
$now = new DateTimeImmutable('2027-01-01 19:00');
$w = next_slot_words(['start' => '2027-01-01T20:00:00+03:00', 'court' => 'Court A', 'courtEn' => 'Court A', 'url' => 'booking.php?court_id=1'], 'Football', $now);
check('the bar: tonight at 8 PM, a link to book it', ['Tonight ' . ltr_isolate('8:00') . ' PM', 'booking.php?court_id=1', ''], [$w['time'], $w['href'], $w['class']]);
check('just after midnight is still tonight', 'Tonight', explode(' ', next_slot_words(['start' => '2027-01-02T00:30:00+03:00', 'court' => 'x', 'url' => 'u'], 'Football', $now)['time'])[0]);
check('the next day is tomorrow', 'Tomorrow', explode(' ', next_slot_words(['start' => '2027-01-02T18:00:00+03:00', 'court' => 'x', 'url' => 'u'], 'Football', $now)['time'])[0]);
check('in the morning it is today', 'Today', explode(' ', next_slot_words(['start' => '2027-01-02T10:00:00+03:00', 'court' => 'x', 'url' => 'u'], 'Football', new DateTimeImmutable('2027-01-02 08:00'))['time'])[0]);
check('nothing free: says so, and goes to the courts', ['No free time soon', '#op-courts', ' is-empty'], array_values(array_intersect_key(next_slot_words(null, 'Tennis', $now), ['time' => 1, 'href' => 1, 'class' => 1])));
check('the bar\'s link survives logging in, its time with it',
      [true, true, false, false],
      [return_to_ok('booking.php?court_id=1&date=2027-01-01&start=20:00&end=21:00'), return_to_ok('booking.php?court_id=1&date=2027-01-01&start=20%3A00&end=21%3A00'),
       return_to_ok('booking.php?court_id=1&date=2027-01-01&start=20:00&end=21:00&x=//evil'), return_to_ok('booking.php?court_id=1&date=<script>')]);

echo "\n----------------------------------------------\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
