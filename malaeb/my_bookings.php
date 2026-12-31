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
    // Only before it starts, the same rule the page uses for showing the
    // button. Cancelling one already played would wipe a used, paid hour
    // off the owner's earnings. A group booking can also be called off by its
    // organiser while the friends are still paying.
    $stmt = $conn->prepare($groups
        ? "UPDATE bookings SET status = 'cancelled', hold_until = NULL
           WHERE booking_id = ? AND user_id = ?
             AND (status = 'confirmed'
                  OR (status = 'pending' AND booking_id IN (SELECT booking_id FROM booking_groups)))
             AND TIMESTAMP(booking_date, start_time) > NOW()"
        : "UPDATE bookings SET status = 'cancelled'
           WHERE booking_id = ? AND user_id = ? AND status = 'confirmed'
             AND TIMESTAMP(booking_date, start_time) > NOW()");
    $stmt->bind_param("ii", $bid, $me);
    $stmt->execute();
    $done = $stmt->affected_rows > 0;

    if ($done) {
        audit('booking.cancelled', ['booking' => $bid]);
        if ($groups) {
            if ($grp = group_find($conn, 'booking', $bid)) {
                $s = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE group_id = ? AND status = 'pending'");
                $s->bind_param("i", $grp['group_id']);
                $s->execute();
                group_tell($conn, $grp, 'called_off');
            }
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
        ? flash('success', __("Booking cancelled."))
        : flash('error', __("That booking could not be cancelled. It may already be cancelled."));
    redirect('my_bookings.php');
}

// Stop a weekly booking: every week still to come is cancelled.
if (isPost() && input($_POST, 'action') === 'stop_series' && series_ready($conn)) {
    csrf_check();
    $sid = (int)($_POST['series_id'] ?? 0);
    $n = series_stop($conn, $sid, $me);
    if ($n) {
        audit('series.stopped', ['series' => $sid, 'weeks' => $n]);
        if ($groups) waitlist_sweep($conn);
    }
    $n ? flash('success', __('Weekly booking stopped: :count weeks to come were cancelled.', ['count' => $n]))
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
$cards = players_ready($conn);
if ($cards) points_award_matches($conn);

// Their own bookings, plus group bookings they paid a share of.
$stmt = $conn->prepare($groups
    ? "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status, b.hold_until,
              b.court_id, " . series_col('b') . " AS series_id,
              b.user_id = ? AS mine,
              TIMESTAMP(b.booking_date, b.start_time) <= NOW() AS started,
              c.name AS court_name, c.sport_type,
              g.token, g.players,
              (SELECT COALESCE(SUM(s.covers), 0) FROM group_shares s WHERE s.group_id = g.group_id AND s.status = 'paid') AS paid_places,
              (SELECT COALESCE(SUM(s.amount_halalas), 0) FROM group_shares s WHERE s.group_id = g.group_id AND s.user_id = ? AND s.status = 'paid') AS my_paid
       FROM bookings b JOIN courts c ON c.court_id = b.court_id
       LEFT JOIN booking_groups g ON g.booking_id = b.booking_id
       WHERE b.user_id = ?
          OR g.group_id IN (SELECT group_id FROM group_shares WHERE user_id = ? AND status = 'paid')
       ORDER BY b.booking_date DESC, b.start_time"
    : "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status,
              NULL AS hold_until, b.court_id, " . series_col('b') . " AS series_id, 1 AS mine,
              TIMESTAMP(b.booking_date, b.start_time) <= NOW() AS started,
              c.name AS court_name, c.sport_type, NULL AS token, NULL AS players, 0 AS paid_places, 0 AS my_paid
       FROM bookings b JOIN courts c ON c.court_id = b.court_id
       WHERE b.user_id = ? ORDER BY b.booking_date DESC, b.start_time");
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
$series_actions = function (array $b) use ($lastWeek): string {
    $sid = (int)$b['series_id'];
    $out = post_button('my_bookings.php', ['action' => 'stop_series', 'series_id' => $sid], __('Stop weekly'),
                       'btn btn-outline btn-sm', __('Stop this weekly booking? Every week still to come is cancelled.'))->html;
    if (isset($lastWeek[$sid]) && $lastWeek[$sid]['last'] === $b['booking_date']) {
        $next = (new DateTimeImmutable($b['booking_date']))->modify('+7 days')->format('Y-m-d');
        $out .= '<a class="btn btn-primary btn-sm" href="booking.php?' . e(http_build_query(['court_id' => (int)$b['court_id'], 'date' => $next,
                'start' => substr($b['start_time'], 0, 5), 'end' => substr($b['end_time'], 0, 5), 'weeks' => max(2, (int)$lastWeek[$sid]['n'])])) . '">'
              . e(__('Continue weekly')) . '</a>';
    }
    return $out;
};

$cancelButton = fn(array $b, string $q) => post_button('my_bookings.php',
    ['action' => 'cancel', 'booking_id' => $b['booking_id']], __('Cancel'), 'btn btn-danger btn-sm', $q)->html;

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
                . $cancelButton($b, __('Cancel this group booking? Everyone who paid a share is told by text.')) . '</div>';
        } elseif ($status === 'confirmed' && !$isPast) {
            $actions = '<div class="row-actions">'
                . '<a class="btn btn-dark btn-sm" href="edit_booking.php?id=' . (int)$b['booking_id'] . '">' . e(__('Edit')) . '</a>'
                . $cancelButton($b, $b['series_id'] ? __('Cancel this week only?') : __('Cancel this booking?'))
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

        $sport = __($b['sport_type']);
        if ($b['series_id']) $sport .= ' · ' . __('Weekly');
        if ($isGroup) {
            $sport .= ' · ' . __('Group: :paid of :players paid', ['paid' => (int)$b['paid_places'], 'players' => (int)$b['players']]);
        }
        $rows .= view('partials/booking_row.html', [
            'court_name'   => $b['court_name'],
            'sport'        => $sport,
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
$content = view('my_bookings.html', [
    'points'   => raw($cards ? '<p class="points-line"><a href="player.php">' . e(__('Your points: :points', ['points' => $pts])) . '</a> · '
                      . e(__('worth :sar SAR off your own share of a group booking', ['sar' => halalas_label($pts * POINT_VALUE_HALALAS)])) . '</p>' : ''),
    'alerts'   => take_flash(),
    'body'     => $body,
    'waitlist' => $waitlist,
]);

render_page('My Bookings', $content);
