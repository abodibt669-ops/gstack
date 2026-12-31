<?php
// edit_booking.php — EDIT A BOOKING (logic). Fills templates/edit_booking.html.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$error = '';
$bid = (int)($_GET['id'] ?? $_POST['booking_id'] ?? 0);

// The user_id condition is what stops one customer from editing another
// customer's booking by changing the id in the address bar.
$stmt = $conn->prepare(
    // Only a paid booking that has not started yet. One that is under way or
    // over has been used: moving it to another day would hand out the same
    // paid hour twice.
    "SELECT b.booking_id, b.court_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.payment_id, " . moves_col('b') . " AS moves_used,
            c.name AS court_name, c.price_per_hour, c.status AS court_status
     FROM bookings b JOIN courts c ON c.court_id = b.court_id
     WHERE b.booking_id = ? AND b.user_id = ? AND b.status = 'confirmed' AND COALESCE(b.payment_id, '') NOT IN ('outside', 'invoice')
       AND TIMESTAMP(b.booking_date, b.start_time) > NOW()"
);
$stmt->bind_param("ii", $bid, $_SESSION['user_id']);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

// A group booking is paid for, share by share, for this exact time: moving it
// would move everyone's game without asking them.
if ($booking && groups_ready($conn) && group_find($conn, 'booking', (int)$booking['booking_id'])) {
    flash('error', __("A group booking can't be moved. Cancel it and book again if the time has to change."));
    redirect('my_bookings.php');
}

// A dust storm marked on this time (includes/storms.php): a free move that
// does not use the one below and works after its deadline, to a date up to
// STORM_MOVE_DAYS after this one.
$storm = $booking && storm_move_ok($conn, $booking);

// The refund policy: one free move, until MOVE_UNTIL_HOURS before the time.
// After that the booking can only be cancelled (and refunded by the rule).
$refunds = refunds_ready($conn);
if ($booking && $refunds && !$storm
    && !can_move((int)$booking['moves_used'], new DateTimeImmutable(), new DateTimeImmutable($booking['booking_date'] . ' ' . $booking['start_time']))) {
    flash('error', (int)$booking['moves_used'] >= FREE_MOVES
        ? __('This booking has had its free move already. It can still be cancelled, by the refund policy.')
        : __('A booking can be moved up to :hours hours before its time. This one is closer than that; it can still be cancelled, by the refund policy.',
             ['hours' => MOVE_UNTIL_HOURS]));
    redirect('my_bookings.php');
}

// Values shown in the form: whatever was submitted, falling back to what is
// stored. Without this a rejected edit threw the customer's typing away.
$formDate  = $booking['booking_date'] ?? '';
$formStart = $booking ? clock($booking['start_time']) : '';
$formEnd   = $booking ? clock($booking['end_time']) : '';

if (isPost() && $booking) {
    csrf_check();
    $formDate = $date = input($_POST, 'booking_date');
    $formStart = $start = input($_POST, 'start_time');
    $formEnd = $end = input($_POST, 'end_time');

    if ($booking['court_status'] !== 'available') {
        // The court went into maintenance after the booking was made. Moving the
        // slot around is not something we should quietly allow.
        $error = __("This court is under maintenance. Please cancel the booking instead.");
    } else {
        // Same rules as booking.php, including the past-date check this page
        // used to be missing entirely.
        $error = validate_slot($date, $start, $end);
    }
    if ($error === '' && $storm && $date > storm_last_date($booking['booking_date'])) {
        $error = __('A free move for the dust storm can go up to :days days after the booking, until :date.',
                    ['days' => STORM_MOVE_DAYS, 'date' => ltr_isolate(storm_last_date($booking['booking_date']))]);
    }

    // The booking is already paid for, at its current length. A longer slot
    // would be hours nobody paid for, and a shorter one money nobody refunds,
    // so editing moves the booking and keeps its length; changing the length
    // means cancelling and booking again (and paying for what is booked).
    if ($error === ''
        && abs(slot_hours(normalize_time($start), normalize_time($end))
               - slot_hours(substr($booking['start_time'], 0, 5), substr($booking['end_time'], 0, 5))) > 0.001) {
        $error = __('A paid booking can be moved but keeps its length. To change how long it is, cancel it and book again.');
    }

    if ($error === '') {
        $start = normalize_time($start);
        $end   = slot_end($start, $end);      // past 24:00 when it ends after midnight

        $conn->begin_transaction();
        try {
            // Same test as booking.php (includes/slots.php): a slot someone is
            // paying for right now (a fresh pending hold) is taken too, and so
            // is an hour the owner closed.
            // The opening hours too, unless the time stays as it is: a booking
            // made before the owner changed the hours stays valid.
            $same = $date === $booking['booking_date'] && $start === $booking['start_time'] && $end === $booking['end_time'];
            $clash = slot_clash($conn, (int)$booking['court_id'], $date, $start, $end, ['lock' => true, 'except' => [$bid], 'hours' => !$same]);
            // A coach booked with it has to be free at the new time too.
            if ($clash === '' && ($bc = coach_for_booking($conn, $bid)) && coach_busy($conn, (int)$bc['coach_id'], $date, $start, $end, $bid)) $clash = 'coach';
            if ($clash !== '') {
                $conn->rollback();
                $error = match ($clash) {
                    'closed' => slot_clash_message('closed'),
                    'hours'  => hours_message(court_week($conn, (int)$booking['court_id']), $date),
                    'coach'  => __('Your coach is booked at that time. Pick another time.'),
                    default  => __("This time slot is already booked."),
                };
            } else {
                // total_price is what was paid, and stays what was paid: the
                // length is unchanged, and a later change to the court's hourly
                // rate is not a reason to rewrite a paid amount.
                $upd = $conn->prepare($refunds && !$storm
                    ? "UPDATE bookings SET booking_date = ?, start_time = ?, end_time = ?, moves_used = moves_used + 1
                       WHERE booking_id = ? AND user_id = ? AND status = 'confirmed'"
                    : "UPDATE bookings SET booking_date = ?, start_time = ?, end_time = ?
                       WHERE booking_id = ? AND user_id = ? AND status = 'confirmed'"
                );
                $upd->bind_param("sssii", $date, $start, $end, $bid, $_SESSION['user_id']);
                $upd->execute();
                $conn->commit();

                audit($storm ? 'booking.storm_moved' : 'booking.moved', ['booking' => $bid, 'to' => "$date $start-$end"]);
                // The old time is free now: tell anyone waiting for it.
                if (groups_ready($conn)) waitlist_sweep($conn, (int)$booking['court_id'], $booking['booking_date']);
                // The new time may be one someone cancelled late: their other half.
                refund_rebooked($conn, $bid);
                flash('success', $storm ? __('Booking moved, free because of the dust storm. Your usual free move is still there.') : __('Booking moved.'));
                redirect('my_bookings.php');
            }
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            throw $e;
        }
    }
}

if (!$booking) {
    $content = view('partials/message.html', [
        'body' => alert_error(raw(e(__('Booking not found.')) . ' <a href="my_bookings.php">' . e(__('Back')) . '</a>')),
    ]);
} else {
    $content = view('edit_booking.html', [
        'court_name' => $booking['court_name'],
        'price'      => number_format((float)$booking['price_per_hour'], 0),
        'rate'       => $booking['price_per_hour'],
        'booking_id' => $booking['booking_id'],
        'date'       => $formDate,
        'start'      => $formStart,
        'end'        => $formEnd,
        'max_date'   => min((new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
                            $storm ? storm_last_date($booking['booking_date']) : '9999-12-31'),
        'alerts'     => $error ? alert_error($error) : '',
        'hours'      => raw(hours_week_html(court_week($conn, (int)$booking['court_id']))),
        'hours_json' => hours_json(court_week($conn, (int)$booking['court_id'])),
        'move_note'  => raw($storm ? '<p class="form-hint move-note storm-note">' . e(__('Dust storm: this move is free and does not use your one free move. Pick any free time up to :date. The price you paid stays the same.',
                                                                              ['date' => ltr_isolate(storm_last_date($booking['booking_date']))])) . '</p>'
                         : ($refunds ? '<p class="form-hint move-note">' . e(__('This is the free move (one per booking, up to :hours hours before). After it the booking can be cancelled but not moved again.',
                                                                              ['hours' => MOVE_UNTIL_HOURS])) . '</p>' : '')),
        'csrf'       => csrf_field(),
    ]);
}

render_page('Edit booking', $content);
