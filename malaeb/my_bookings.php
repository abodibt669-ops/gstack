<?php
// my_bookings.php — MY BOOKINGS (logic). Fills templates/my_bookings.html.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$me     = (int)$_SESSION['user_id'];
$groups = groups_ready($conn);

// Cancelling used to be a plain link: my_bookings.php?cancel=7. Any other site
// could then cancel a logged-in customer's booking just by putting
// <img src="http://localhost/malaeb/my_bookings.php?cancel=7"> on a page they
// visit — the browser sends the session cookie along without being asked.
// Now it is a POST carrying a token only our own pages know.
if (isPost() && input($_POST, 'action') === 'cancel') {
    csrf_check();
    $bid = (int)($_POST['booking_id'] ?? 0);
    // A group still being paid for was never a confirmed booking: everyone who
    // paid gets it all back. Anything confirmed follows the time rule.
    $was = $conn->prepare("SELECT status FROM bookings WHERE booking_id = ? AND user_id = ?");
    $was->bind_param("ii", $bid, $me);
    $was->execute();
    $collecting = ($was->get_result()->fetch_assoc()['status'] ?? '') === 'pending';
    // Only before it starts, the same rule the page uses for showing the
    // button. Cancelling one already played would wipe a used, paid hour
    // off the owner's earnings. A group booking can also be called off by its
    // organiser while the friends are still paying.
    $stmt = $conn->prepare($groups
        ? "UPDATE bookings SET status = 'cancelled', hold_until = NULL
           WHERE booking_id = ? AND user_id = ? AND COALESCE(payment_id, '') NOT IN ('outside', 'invoice')
             AND (status = 'confirmed'
                  OR (status = 'pending' AND booking_id IN (SELECT booking_id FROM booking_groups)))
             AND TIMESTAMP(booking_date, start_time) > NOW()"
        : "UPDATE bookings SET status = 'cancelled'
           WHERE booking_id = ? AND user_id = ? AND status = 'confirmed' AND COALESCE(payment_id, '') NOT IN ('outside', 'invoice')
             AND TIMESTAMP(booking_date, start_time) > NOW()");
    $stmt->bind_param("ii", $bid, $me);
    $stmt->execute();
    $done = $stmt->affected_rows > 0;
    $back = 0;

    if ($done) {
        audit('booking.cancelled', ['booking' => $bid]);
        if ($groups) {
            if ($grp = group_find($conn, 'booking', $bid)) {
                $s = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE group_id = ? AND status = 'pending'");
                $s->bind_param("i", $grp['group_id']);
                $s->execute();
            }
        }
        $back = cancel_refunds($conn, $bid, $collecting ? 'unfilled' : 'customer');
        if ($groups) {
            if ($grp ?? null) group_tell($conn, $grp, 'called_off');
            $b = $conn->prepare("SELECT court_id, booking_date FROM bookings WHERE booking_id = ?");
            $b->bind_param("i", $bid);
            $b->execute();
            $row = $b->get_result()->fetch_assoc();
            waitlist_sweep($conn, (int)$row['court_id'], $row['booking_date']);
        }
    }
    // Say something either way. The old code showed a blank message when the
    // cancel did nothing, so a failed cancel looked identical to a page reload.
    $done
        ? flash('success', match (true) {
              ($wait = refund_waiting_total($conn, $bid)) !== null && ($grp ?? null)
                  => __('Group booking cancelled. Each payer is refunded once the time has passed: all of their share if someone else books it, :pct% if not.', ['pct' => REFUND_LATE_PERCENT]),
              $wait !== null => __('Booking cancelled. You are refunded once the time has passed: :all SAR if someone else books it, :sar SAR if not.',
                                   ['all' => halalas_label($wait[1]), 'sar' => halalas_label($wait[0])]),
              $back > 0 && ($grp ?? null) => __('Group booking cancelled. :sar SAR in all is being refunded to everyone who paid.', ['sar' => halalas_label($back)]),
              $back > 0                   => __('Booking cancelled. :sar SAR is being refunded.', ['sar' => halalas_label($back)]),
              default                     => __("Booking cancelled."),
          })
        : flash('error', __("That booking could not be cancelled. It may already be cancelled."));
    redirect('my_bookings.php');
}

// Stop a weekly booking: every week still to come is cancelled.
if (isPost() && input($_POST, 'action') === 'stop_series' && series_ready($conn)) {
    csrf_check();
    $sid = (int)($_POST['series_id'] ?? 0);
    // The paid weeks to come, so each can be refunded by its own date.
    $wk = $conn->prepare("SELECT booking_id FROM bookings WHERE series_id = ? AND user_id = ? AND status = 'confirmed'
                          AND TIMESTAMP(booking_date, start_time) > NOW()");
    $wk->bind_param("ii", $sid, $me);
    $wk->execute();
    $paidWeeks = array_column($wk->get_result()->fetch_all(MYSQLI_ASSOC), 'booking_id');
    $n = series_stop($conn, $sid, $me);
    $back = 0;
    if ($n) {
        audit('series.stopped', ['series' => $sid, 'weeks' => $n]);
        foreach ($paidWeeks as $wid) $back += cancel_refunds($conn, (int)$wid, 'customer');
        if ($groups) waitlist_sweep($conn);
    }
    $n ? flash('success', $back > 0
            ? __('Weekly booking stopped: :count weeks to come were cancelled. :sar SAR is being refunded.', ['count' => $n, 'sar' => halalas_label($back)])
            : __('Weekly booking stopped: :count weeks to come were cancelled.', ['count' => $n]))
       : flash('error', __('There are no weeks to come left in that booking.'));
    redirect('my_bookings.php');
}

if (isPost() && input($_POST, 'action') === 'leave_wait' && $groups) {
    csrf_check();
    waitlist_remove($conn, $me, (int)($_POST['wait_id'] ?? 0))
        ? flash('success', __('Removed from the waiting list.'))
        : flash('error', __('That time is no longer on your waiting list.'));
    redirect('my_bookings.php');
}

if ($groups) {
    group_settle($conn);
    waitlist_sweep($conn);
}
refunds_settle($conn);               // late cancels whose time has passed
reminders_send($conn);               // the text REMINDER_HOURS before the time
referrals_settle($conn);             // a friend's first game played: credit both
$cards = players_ready($conn);
if ($cards) points_award_matches($conn);

// Their own bookings, plus group bookings they paid a share of.
$stmt = $conn->prepare($groups
    ? "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status, b.hold_until, b.payment_id,
              b.court_id, " . series_col('b') . " AS series_id, " . moves_col('b') . " AS moves_used,
              b.user_id = ? AS mine,
              TIMESTAMP(b.booking_date, b.start_time) <= NOW() AS started,
              c.name AS court_name, c.sport_type,
              g.token, g.players,
              (SELECT COALESCE(SUM(s.covers), 0) FROM group_shares s WHERE s.group_id = g.group_id AND s.status = 'paid') AS paid_places,
              (SELECT COALESCE(SUM(s.amount_halalas), 0) FROM group_shares s WHERE s.group_id = g.group_id AND s.user_id = ? AND s.status = 'paid') AS my_paid
       FROM bookings b JOIN courts c ON c.court_id = b.court_id
       LEFT JOIN booking_groups g ON g.booking_id = b.booking_id
       WHERE (b.user_id = ? AND " . not_outside_sql('b') . ")
          OR g.group_id IN (SELECT group_id FROM group_shares WHERE user_id = ? AND status = 'paid')
       ORDER BY b.booking_date DESC, b.start_time"
    : "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status, b.payment_id,
              NULL AS hold_until, b.court_id, " . series_col('b') . " AS series_id, " . moves_col('b') . " AS moves_used, 1 AS mine,
              TIMESTAMP(b.booking_date, b.start_time) <= NOW() AS started,
              c.name AS court_name, c.sport_type, NULL AS token, NULL AS players, 0 AS paid_places, 0 AS my_paid
       FROM bookings b JOIN courts c ON c.court_id = b.court_id
       WHERE b.user_id = ? AND " . not_outside_sql('b') . " ORDER BY b.booking_date DESC, b.start_time");
$groups ? $stmt->bind_param("iiii", $me, $me, $me, $me) : $stmt->bind_param("i", $me);
$stmt->execute();
$bookings = $stmt->get_result();

// A weekly booking's own buttons, on each week to come: stop the rest, and on
// its last week, carry on for as many weeks again.
$lastWeek = [];
if (series_ready($conn)) {
    $lw = $conn->prepare("SELECT series_id, MAX(booking_date) AS last, COUNT(*) AS n FROM bookings
                          WHERE user_id = ? AND series_id IS NOT NULL AND status = 'confirmed' GROUP BY series_id");
    $lw->bind_param("i", $me);
    $lw->execute();
    foreach ($lw->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $lastWeek[(int)$r['series_id']] = $r;
}
$series_actions = function (array $b) use ($lastWeek, $conn): string {
    $sid = (int)$b['series_id'];
    $q = __('Stop this weekly booking? Every week still to come is cancelled.');
    if (refunds_ready($conn)) {
        $q .= ' ' . __('Each week is refunded by its own date: in full if it is :hours hours or more away, :pct% if it is closer.',
                       ['hours' => REFUND_FULL_HOURS, 'pct' => REFUND_LATE_PERCENT]);
    }
    $out = post_button('my_bookings.php', ['action' => 'stop_series', 'series_id' => $sid], __('Stop weekly'),
                       'btn btn-outline btn-sm', $q)->html;
    if (isset($lastWeek[$sid]) && $lastWeek[$sid]['last'] === $b['booking_date']) {
        $next = (new DateTimeImmutable($b['booking_date']))->modify('+7 days')->format('Y-m-d');
        $out .= '<a class="btn btn-primary btn-sm" href="booking.php?' . e(http_build_query(['court_id' => (int)$b['court_id'], 'date' => $next,
                'start' => clock($b['start_time']), 'end' => clock($b['end_time']), 'weeks' => max(2, (int)$lastWeek[$sid]['n'])])) . '">'
              . e(__('Continue weekly')) . '</a>';
    }
    return $out;
};

// The cancel button says what the refund policy gives right now.
$refunds = refunds_ready($conn);
$cancelButton = function (array $b, bool $group = false, bool $collecting = false) use ($conn): string {
    [$label, $q] = cancel_button_text($conn, $b, $group, $collecting);
    return post_button('my_bookings.php', ['action' => 'cancel', 'booking_id' => $b['booking_id']], $label, 'btn btn-danger btn-sm', $q)->html;
};
// One free move, until MOVE_UNTIL_HOURS before the time (before migration 011:
// moving as before).
$moveButton = function (array $b) use ($refunds, $conn): string {
    // A dust storm marked on this time: a free move that keeps the usual one (includes/storms.php).
    if (storm_move_ok($conn, $b)) {
        return '<a class="btn btn-primary btn-sm" href="edit_booking.php?id=' . (int)$b['booking_id'] . '">' . e(__('Move for free (dust storm)')) . '</a>';
    }
    if ($refunds && !can_move((int)$b['moves_used'], new DateTimeImmutable(), new DateTimeImmutable($b['booking_date'] . ' ' . $b['start_time']))) return '';
    return '<a class="btn btn-dark btn-sm" href="edit_booking.php?id=' . (int)$b['booking_id'] . '">'
         . e($refunds ? __('Move (free, once)') : __('Edit')) . '</a>';
};

if ($bookings->num_rows === 0) {
    $body = view('my_bookings_empty.html');
} else {
    $rows = '';
    while ($b = $bookings->fetch_assoc()) {
        // A booking whose date has passed cannot be edited or cancelled, and
        // saying so beats offering buttons that only produce an error.
        // "Past" from the moment it starts, matching what edit_booking.php and
        // the cancel above accept.
        $isPast  = (int)$b['started'] === 1;
        $isGroup = $b['token'] !== null;
        $mine    = (int)$b['mine'] === 1;
        $open    = $isGroup ? '<a class="btn btn-dark btn-sm" href="group.php?t=' . e($b['token']) . '">' . e(__('Open')) . '</a>' : '';
        $status  = $b['status'];
        $label   = __(ucfirst($status));
        if ($isGroup && $status === 'pending') {
            $label = $b['hold_until'] === null ? __('Pending') : __('Friends paying');
        }

        if ($isGroup && !$mine && $isPast && $status === 'confirmed' && $cards && rateable_booking($conn, (int)$b['booking_id'], $me)) {
            $actions = '<div class="row-actions">' . $open . '<a class="btn btn-primary btn-sm" href="rate.php?booking=' . (int)$b['booking_id'] . '">' . e(__('Rate players')) . '</a></div>';
        } elseif ($isGroup && !$mine) {
            $actions = '<div class="row-actions">' . $open . '</div>';
        } elseif ($isGroup && !$isPast && in_array($status, ['pending', 'confirmed'], true)) {
            $actions = '<div class="row-actions">' . $open
                . $cancelButton($b, true, $status === 'pending') . '</div>';
        } elseif ($status === 'confirmed' && !$isPast) {
            $actions = '<div class="row-actions">'
                . $moveButton($b)
                . $cancelButton($b)
                . ($b['series_id'] ? $series_actions($b) : '')
                . '</div>';
        } elseif ($status === 'pending' && !$isPast && $b['series_id']) {
            $actions = '<a class="btn btn-primary btn-sm" href="series_pay.php?series=' . (int)$b['series_id'] . '">' . e(__('Pay now')) . '</a>';
        } elseif ($status === 'confirmed') {
            $rate = $cards && rateable_booking($conn, (int)$b['booking_id'], $me)
                ? '<a class="btn btn-primary btn-sm" href="rate.php?booking=' . (int)$b['booking_id'] . '">' . e(__('Rate players')) . '</a>' : '';
            $actions = '<div class="row-actions"><span class="muted">' . e(__('Past')) . '</span>' . $open . $rate . '</div>';
        } elseif ($status === 'pending' && !$isPast) {
            $actions = '<a class="btn btn-primary btn-sm" href="pay.php?booking_id='
                . (int)$b['booking_id'] . '">' . e(__('Pay now')) . '</a>';
        } else {
            $actions = $open ?: '<span class="muted">-</span>';
        }
        // What came back on a cancelled booking.
        if ($refunds && $status === 'cancelled' && ($w = refund_waiting_for($conn, (int)$b['booking_id'], $me)) !== null) {
            $actions = '<div class="row-actions"><span class="refund-note">' . e(__('Refund after the time: :sar to :all SAR', ['sar' => halalas_label($w[0]), 'all' => halalas_label($w[1])])) . '</span>'
                     . ($open ? $open : '') . '</div>';
        } elseif ($refunds && $status === 'cancelled' && ($got = refunded_for($conn, (int)$b['booking_id'], $me)) > 0) {
            $actions = '<div class="row-actions"><span class="refund-note">' . e(__('Refunded :sar SAR', ['sar' => halalas_label($got)])) . '</span>'
                     . ($open ? $open : '') . '</div>';
        }

        $sport = __($b['sport_type']);
        if ($b['series_id']) $sport .= ' · ' . __('Weekly');
        if ($isGroup) {
            $sport .= ' · ' . __('Group: :paid of :players paid', ['paid' => (int)$b['paid_places'], 'players' => (int)$b['players']]);
        }
        $rows .= view('partials/booking_row.html', [
            'court_name'   => $b['court_name'],
            'sport'        => $sport,
            'extras'       => raw((($xl = extras_label(booking_extras($conn, (int)$b['booking_id']))) !== ''
                                  ? '<span class="extras-line">' . e(__('Extras: :list', ['list' => $xl])) . '</span>' : '')
                                  . coach_line_html($conn, (int)$b['booking_id'])
                                  . ($status === 'confirmed' ? starts_soon_html($b['booking_date'], $b['start_time']) : '')),
            'date'         => $b['booking_date'],
            'time'         => time_range($b['start_time'], $b['end_time']),
            'total'        => $isGroup && !$mine
                ? __('Your share: :amount', ['amount' => halalas_label((int)$b['my_paid'])])
                : number_format((float)$b['total_price'], 2),
            'status_class' => $status,
            'status'       => $label,
            'actions'      => raw($actions),
        ])->html;
    }
    $body = view('my_bookings_table.html', ['rows' => raw($rows)]);
}

// The waiting list.
$waits = '';
foreach (waitlist_for_user($conn, $me) as $w) {
    $free = $w['status'] === 'notified';
    $waits .= view('partials/waitlist_row.html', [
        'court_name'   => $w['court_name'],
        'sport'        => __($w['sport_type']),
        'date'         => $w['booking_date'],
        'time'         => time_range($w['start_time'], $w['end_time']),
        'status_class' => $free ? 'confirmed' : 'pending',
        'status'       => $free ? __('Free now') : __('Waiting'),
        'actions'      => raw('<div class="row-actions">'
            . ($free ? '<a class="btn btn-primary btn-sm" href="' . e(waitlist_book_url($w)) . '">' . e(__('Book it now')) . '</a>' : '')
            . post_button('my_bookings.php', ['action' => 'leave_wait', 'wait_id' => $w['wait_id']], __('Remove'), 'btn btn-dark btn-sm')->html
            . '</div>'),
    ])->html;
}
$waitlist = $waits !== '' ? view('my_bookings_waitlist.html', ['rows' => raw($waits)]) : '';

$pts = $cards ? points_balance($conn, $me) : 0;
[$credits, $creditUntil] = credits_waiting($conn, $me);
$friendCredit = referrals_ready($conn) ? referral_credit_waiting($conn, $me) : 0;     // includes/referrals.php
if ($friendCredit) $credits = max(0, $credits - referral_credits_count($conn, $me));
$content = view('my_bookings.html', [
    'points'   => raw(($cards ? '<p class="points-line"><a href="player.php">' . e(__('Your points: :points', ['points' => $pts])) . '</a> · '
                      . e(__('worth :sar SAR off your own share of a group booking', ['sar' => halalas_label($pts * POINT_VALUE_HALALAS)])) . '</p>' : '')
                  . ($credits ? '<p class="points-line credit-line">' . e(__(':pct% off your next booking, until :date, because the court cancelled one of yours. It comes off at the checkout.',
                                                                         ['pct' => COURT_CANCEL_CREDIT_PERCENT, 'date' => ltr_isolate($creditUntil)])) . '</p>' : '')
                  . ($friendCredit ? '<p class="points-line credit-line"><a href="invite.php">' . e(__(':sar SAR off a booking from inviting a friend. It comes off at the checkout.', ['sar' => halalas_label($friendCredit)])) . '</a></p>' : '')
                  // Last-minute alerts on or off (includes/lastminute.php).
                  . (lastminute_ready($conn) ? '<div class="points-line deal-line"><span>' . e(deal_alerts_on($conn, $me)
                        ? __('Last-minute alerts are on: a text when a court near you is free within the hour, at a lower price.')
                        : __('Want a text when a court near you is free within the hour, at a lower price?')) . '</span> '
                        . post_button('deals.php', ['on' => deal_alerts_on($conn, $me) ? '0' : '1'], deal_alerts_on($conn, $me) ? __('Turn off') : __('Turn on'), 'btn btn-outline btn-sm')->html . '</div>' : '')),
    'alerts'   => take_flash(),
    'body'     => $body,
    'waitlist' => $waitlist,
]);

render_page('My Bookings', $content);
