<?php
// owner/numbers.php — a court owner's numbers: hours booked this week, the
// times that are usually empty, income (includes/numbers.php). Each owner
// sees their own courts only; an admin sees every court.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$ownerId = isAdmin() ? 0 : (int)$_SESSION['user_id'];
refunds_settle($conn);

$today = new DateTimeImmutable('today');
[$sun, $sat]   = numbers_week($today);
[$lsun, $lsat] = [$sun->modify('-7 days'), $sat->modify('-7 days')];
$histFrom      = $sun->modify('-' . NUMBERS_WEEKS . ' weeks');
$monthFrom     = $today->modify('first day of this month');
$lastMonthFrom = $monthFrom->modify('-1 month');
$d = fn(DateTimeImmutable $x) => $x->format('Y-m-d');

$hoursRows = ''; $emptyBlocks = '';
$weekHours = 0.0;
$income = ['week' => [0, 0], 'month' => [0, 0], 'last' => [0, 0]];
foreach (numbers_courts($conn, $ownerId) as $c) {
    $cid  = (int)$c['court_id'];
    $now  = numbers_bookings($conn, $cid, $d($sun), $d($sat));
    $last = numbers_bookings($conn, $cid, $d($lsun), $d($lsat));
    $weekHours += numbers_hours($now);
    $hoursRows .= view('owner/numbers_hours_row.html', [
        'court' => $c['name'],
        'this'  => numbers_h(numbers_hours($now)),
        'last'  => numbers_h(numbers_hours($last)),
    ])->html;

    foreach (['week' => [$sun, $sat], 'month' => [$monthFrom, $monthFrom->modify('last day of this month')],
              'last' => [$lastMonthFrom, $lastMonthFrom->modify('last day of this month')]] as $k => [$a, $z]) {
        [$ct, $xt] = numbers_income($conn, numbers_bookings($conn, $cid, $d($a), $d($z)));
        $income[$k][0] += $ct; $income[$k][1] += $xt;
    }

    // The times usually empty, from the full weeks before this one.
    $hist = numbers_bookings($conn, $cid, $d($histFrom), $d($sun->modify('-1 day')));
    $lines = '';
    if ($hist) {
        $ranges = numbers_empty_ranges(numbers_counts($hist), NUMBERS_WEEKS, NUMBERS_DAY_FROM, NUMBERS_DAY_TO, NUMBERS_EMPTY_PERCENT);
        foreach (PRICE_DAYS as $i => $day) {
            $text = implode(' · ', array_map(fn($r) => time_range(numbers_clock($r[0]), numbers_clock($r[1]), '–'), $ranges[$i]));
            $lines .= '<li><strong>' . e(__(PRICE_DAY_NAMES[$day])) . '</strong> '
                    . ($text !== '' ? e($text) : '<span class="muted">' . e(__('Usually booked')) . '</span>') . '</li>';
        }
    }
    $emptyBlocks .= view('owner/numbers_empty.html', [
        'court' => $c['name'],
        'list'  => raw($lines !== '' ? '<ul class="empty-times">' . $lines . '</ul>'
                                     : '<p class="muted">' . e(__('Not enough past bookings yet to tell.')) . '</p>'),
    ])->html;
}
if ($hoursRows === '') $hoursRows = '<tr><td colspan="3" class="muted">' . e(__('No courts yet — add your first one to start taking bookings.')) . '</td></tr>';

$incomeRows = '';
foreach (['week' => __('This week'), 'month' => __('This month'), 'last' => __('Last month')] as $k => $label) {
    $incomeRows .= view('owner/numbers_income_row.html', [
        'period' => $label,
        'court'  => halalas_label($income[$k][0]),
        'extras' => halalas_label($income[$k][1]),
        'total'  => halalas_label($income[$k][0] + $income[$k][1]),
    ])->html;
}

render_page('Your numbers', view('owner/numbers.html', [
    'week'         => ltr_isolate($d($sun) . ' – ' . $d($sat)),
    'stat_hours'   => numbers_h($weekHours),
    'stat_week'    => number_format(($income['week'][0] + $income['week'][1]) / 100, 0),
    'stat_month'   => number_format(($income['month'][0] + $income['month'][1]) / 100, 0),
    'hours_rows'   => raw($hoursRows),
    'empty_blocks' => raw($emptyBlocks),
    'empty_rule'   => __('Booked in fewer than :pct% of the last :weeks weeks, between :from and :to.', [
                          'pct' => NUMBERS_EMPTY_PERCENT, 'weeks' => NUMBERS_WEEKS,
                          'from' => ltr_isolate(numbers_clock(NUMBERS_DAY_FROM * 60)), 'to' => ltr_isolate(numbers_clock(NUMBERS_DAY_TO * 60))]),
    'income_rows'  => raw($incomeRows),
]), '../');
