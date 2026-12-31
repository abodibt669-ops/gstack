<?php
// ============================================================
//  slots_tests.php — times past midnight, closed hours, opening hours and
//  the opening's nearest free time: the rules that need no database (includes/slots.php,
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
require_once __DIR__ . '/../includes/template.php';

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

echo "\nOpening hours (includes/slots.php)\n";
// 4 PM to 3 AM every day; Friday off; Saturday from 1 PM. 2027-01-01 is a Friday.
$week = [[960, 1620], [960, 1620], [960, 1620], [960, 1620], [960, 1620], null, [780, 1620]];
check('no hours set: any time can be booked', true, hours_allow([], '2027-01-03', '04:00:00', '05:00:00'));
check('Sunday 8 to 9 PM is inside 4 PM to 3 AM', true, hours_allow($week, '2027-01-03', '20:00:00', '21:00:00'));
check('11 PM to 1 AM, past midnight, is inside', true, hours_allow($week, '2027-01-03', '23:00:00', '25:00:00'));
check('after midnight on the next date (Monday 1 to 2 AM) is the Sunday evening\'s hours', true, hours_allow($week, '2027-01-04', '01:00:00', '02:00:00'));
check('2 to 4 AM runs past closing at 3', false, hours_allow($week, '2027-01-04', '02:00:00', '04:00:00'));
check('3 to 4 PM is before opening', false, hours_allow($week, '2027-01-03', '15:00:00', '16:00:00'));
check('the day off: Friday evening is refused', false, hours_allow($week, '2027-01-01', '20:00:00', '21:00:00'));
check('... but early Friday morning is still Thursday night\'s hours', true, hours_allow($week, '2027-01-01', '01:00:00', '03:00:00'));
check('... and early Saturday morning is refused (Friday was off)', false, hours_allow($week, '2027-01-02', '01:00:00', '02:00:00'));
check('Saturday opens at 1 PM', [true, false], [hours_allow($week, '2027-01-02', '13:00:00', '14:00:00'), hours_allow($week, '2027-01-02', '12:30:00', '13:30:00')]);
$allDay = array_fill(0, 7, [360, 1800]);    // 6 AM to 6 AM: open round the clock
check('open 24 hours every day: a booking across 6 AM is inside (the days join)', true, hours_allow($allDay, '2027-01-03', '05:00:00', '07:00:00'));
check('the spans around Sunday: Saturday from 1 PM, Sunday, Monday', [[-660, 180], [960, 1620], [2400, 3060]], hours_spans($week, '2027-01-03'));
check('days that touch join into one span', [[-1080, 3240]], hours_spans($allDay, '2027-01-03'));
$since = new DateTimeImmutable('2027-01-03 10:00');
$closed = hours_closed_spans($week, $since, 2);
$at = fn(string $t): int => (new DateTimeImmutable($t))->getTimestamp();
check('the closed times: Sunday 3 AM to 4 PM, then Monday 3 AM to 4 PM',
      true, in_array([$at('2027-01-03 03:00'), $at('2027-01-03 16:00')], $closed, true) && in_array([$at('2027-01-04 03:00'), $at('2027-01-04 16:00')], $closed, true));
check('the nearest free hour from Sunday 10 AM is 4 PM, the opening', $at('2027-01-03 16:00'),
      first_free_start($at('2027-01-03 10:00'), $at('2027-01-10 10:00'), 60, $closed));
check('from Thursday 2:30 AM the free hour is not 2:30 (it would run past 3): Thursday 4 PM', $at('2026-12-31 16:00'),
      first_free_start($at('2026-12-31 02:30'), $at('2027-01-07 00:00'), 60, hours_closed_spans($week, new DateTimeImmutable('2026-12-31 02:30'), 3)));
check('Friday off: from Friday noon the next free hour is Saturday 1 PM', $at('2027-01-02 13:00'),
      first_free_start($at('2027-01-01 12:00'), $at('2027-01-08 00:00'), 60, hours_closed_spans($week, new DateTimeImmutable('2027-01-01 12:00'), 3)));
check('no hours set: nothing is closed', [], hours_closed_spans([], $since, 3));
check('a day\'s hours as people read them', [ltr_isolate('16:00 - 03:00'), 'Closed', 'Open 24 hours'], [hours_words([960, 1620]), hours_words(null), hours_words([360, 1800])]);
check('why a time is refused, with that day\'s hours', ['On Sunday this court is open ' . ltr_isolate('16:00 - 03:00') . '. Please choose a time inside those hours.',
      'This court is closed on Friday. Please choose another day.'], [hours_message($week, '2027-01-03'), hours_message($week, '2027-01-01')]);
check('the court card: today\'s hours, or closed today', [true, true],
      [str_contains(hours_today_html($week, '2027-01-03'), 'Open today'), str_contains(hours_today_html($week, '2027-01-01'), 'Closed today')]);
check('no hours set: the card and the booking page show none', ['', '', '{"days":[],"special":[]}'], [hours_today_html([]), hours_week_html([]), hours_json([])]);
check('the week for the form\'s script, Sunday first, null on a day off', '{"days":[[960,1620],[960,1620],[960,1620],[960,1620],[960,1620],null,[780,1620]],"special":[]}', hours_json($week));

echo "\nSpecial hours (Ramadan, Eid) on top of the week\n";
// The same week, with Ramadan evenings 9 PM to 3 AM from Sunday 3 to Tuesday 5
// January 2027, and Eid closed on Wednesday 6.
$ram = $week + ['special' => [['id' => 1, 'kind' => 'ramadan', 'from' => '2027-01-03', 'to' => '2027-01-05', 'h' => [1260, 1620]],
                              ['id' => 2, 'kind' => 'eid_fitr', 'from' => '2027-01-06', 'to' => '2027-01-06', 'h' => null]]];
check('in Ramadan the weekly 5 PM is refused, 9 PM is fine', [false, true],
      [hours_allow($ram, '2027-01-03', '17:00', '18:00'), hours_allow($ram, '2027-01-03', '21:00', '23:00')]);
check('the day before Ramadan keeps the weekly hours', true, hours_allow($ram, '2027-01-02', '17:00', '18:00'));
check('Eid closed: nothing that day, but 1 AM after the last Ramadan evening is fine', [false, true],
      [hours_allow($ram, '2027-01-06', '17:00', '18:00'), hours_allow($ram, '2027-01-06', '01:00', '02:00')]);
check('after Eid the week is back', true, hours_allow($ram, '2027-01-07', '17:00', '18:00'));
check('the refusal names the special hours', ['On ' . ltr_isolate('2027-01-04') . ' (Ramadan hours) this court is open ' . ltr_isolate('21:00 - 03:00') . '. Please choose a time inside those hours.',
      'This court is closed on ' . ltr_isolate('2027-01-06') . ' (Eid al-Fitr). Please choose another day.'],
      [hours_message($ram, '2027-01-04'), hours_message($ram, '2027-01-06')]);
check('the court card says it is Ramadan hours', true, str_contains(hours_today_html($ram, '2027-01-04'), 'Ramadan hours'));
$closedR = hours_closed_spans($ram, new DateTimeImmutable('2027-01-03 10:00'), 3);
check('the nearest free hour on the first Ramadan day is 9 PM', $at('2027-01-03 21:00'),
      first_free_start($at('2027-01-03 10:00'), $at('2027-01-10 00:00'), 60, $closedR));
$only = array_fill(0, 7, [0, 1440]) + ['weekly' => false, 'special' => [$ram['special'][1]]];
check('special hours alone: open any time except Eid', [true, false, false],
      [hours_allow($only, '2027-01-05', '10:00', '11:00'), hours_allow($only, '2027-01-06', '10:00', '11:00'), hours_weekly_set($only)]);
check('special hours alone: no card line on an ordinary day', '', hours_today_html($only, '2027-01-05'));
check('the form\'s script gets the special runs', '{"from":"2027-01-03","to":"2027-01-05","h":[1260,1620]}',
      json_encode(json_decode(hours_json($ram), true)['special'][0]));
check('dates as people read them', ['3 Jan - 5 Jan 2027', '6 Jan 2027', '28 Dec 2026 - 2 Jan 2027'],
      [date_range_words('2027-01-03', '2027-01-05'), date_range_words('2027-01-06', '2027-01-06'), date_range_words('2026-12-28', '2027-01-02')]);

echo "\n----------------------------------------------\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
