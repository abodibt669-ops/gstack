<?php
// booking.php — CREATE A BOOKING (logic). Fills templates/booking.html.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$error = '';
$offerWait = null;     // the time to offer the waiting list for, when it was taken
$groups = groups_ready($conn);

$courtId = (int)($_GET['court_id'] ?? $_POST['court_id'] ?? 0);
$stmt = $conn->prepare(
    // Unlisted courts are refused here too. Filtering only the listings
    // would leave the court bookable to anyone who kept the link.
    "SELECT court_id, name, sport_type, location, price_per_hour
     FROM courts WHERE court_id = ? AND status = 'available' AND is_published = 1"
);
$stmt->bind_param("i", $courtId);
$stmt->execute();
$court = $stmt->get_result()->fetch_assoc();

// Values for the form: what was submitted, else what a waiting-list link
// carries (booking.php?court_id=..&date=..&start=..&end=..).
$fDate  = input($_GET, 'date');
$fStart = input($_GET, 'start');
$fEnd   = input($_GET, 'end');
$fPlayers = 1;
$weekly = series_ready($conn);
$fWeeks = $weekly ? max(1, min(WEEKLY_MAX_WEEKS, (int)($_GET['weeks'] ?? 1))) : 1;
// Booking an accepted team challenge (team.php): its court, time and both
// teams' players, as one group booking.
$challenge = null;
$cid = (int)($_GET['challenge'] ?? $_POST['challenge'] ?? 0);
if ($cid && $court && social_ready($conn)) {
    $ch = challenge_find($conn, $cid);
    if ($ch && $ch['status'] === 'accepted' && !$ch['booking_id'] && (int)$ch['home_captain'] === (int)$_SESSION['user_id'] && (int)$ch['court_id'] === $courtId) {
        $challenge = $ch;
        $fDate = $ch['play_date']; $fStart = clock($ch['start_time']); $fEnd = clock($ch['end_time']);
        $fPlayers = max(GROUP_MIN_PLAYERS, min(GROUP_MAX_PLAYERS, challenge_players($conn, $ch)));
    }
}
// Extras the court offers (rackets, balls, water...), picked on the form.
$offer = $court ? court_extras($conn, (int)$court['court_id']) : [];

if ($groups) {
    group_settle($conn);           // group bookings whose time ran out free their slots
    waitlist_sweep($conn);         // and holds that simply ran out are noticed
}

// A time brought here by a link (the home page's nearest free time, a
// waiting-list text) is checked again on arrival: it may have gone since.
$gone = '';
if (!isPost() && $court && $fDate !== '' && validate_slot($fDate, $fStart, $fEnd) === '') {
    $s = normalize_time($fStart); $e = slot_end($s, $fEnd);
    $clash = slot_clash($conn, $courtId, $fDate, $s, $e);
    if ($clash !== '') {
        $next = court_next_free($conn, $courtId, slot_at($fDate, $s), slot_minutes($e) - slot_minutes($s));
        $gone = ($clash === 'hours' ? hours_message(court_week($conn, $courtId), $fDate) : __('This time was taken a moment ago.')) . ' ' . ($next
            ? __('The next free time on this court: :when.', ['when' => ltr_isolate($next->format('Y-m-d') . ' ' . time_range($next->format('H:i'), $next->modify('+' . (slot_minutes($e) - slot_minutes($s)) . ' minutes')->format('H:i')))])
            : __('Please choose another time.'));
        if ($next) {
            $fDate = $next->format('Y-m-d'); $fStart = $next->format('H:i');
            $fEnd = $next->modify('+' . (slot_minutes($e) - slot_minutes($s)) . ' minutes')->format('H:i');
        }
    }
}

// Join the waiting list for a time that was taken.
if (isPost() && $court && $groups && input($_POST, 'action') === 'waitlist') {
    csrf_check();
    $date  = input($_POST, 'booking_date');
    $start = input($_POST, 'start_time');
    $end   = input($_POST, 'end_time');
    $why = validate_slot($date, $start, $end);
    if ($why === '') {
        $r = waitlist_join($conn, (int)$_SESSION['user_id'], $courtId, $date, normalize_time($start), slot_end($start, $end));
        match ($r) {
            'added'  => flash('success', __("You're on the waiting list. We'll text you the moment this time frees up, and it will show at the top of the site.")),
            'exists' => flash('success', __("You're already on the waiting list for this time.")),
            'limit'  => flash('error', __('You can wait for up to :count times at once. Remove one in My Bookings first.', ['count' => WAITLIST_MAX_ACTIVE])),
            'free'   => flash('success', __('Good news: this time is free now. Book it below.')),
            'hours'  => flash('error', hours_message(court_week($conn, $courtId), $date)),
            default  => flash('error', __('This time has already started.')),
        };
        if ($r === 'free') {
            redirect('booking.php?' . http_build_query(['court_id' => $courtId, 'date' => $date, 'start' => substr($start, 0, 5), 'end' => substr($end, 0, 5)]));
        }
        redirect($r === 'added' || $r === 'exists' ? 'my_bookings.php' : 'booking.php?court_id=' . $courtId);
    }
    flash('error', $why);
    redirect('booking.php?court_id=' . $courtId);
}

if (isPost() && $court) {
    csrf_check();
    $fDate  = $date  = input($_POST, 'booking_date');
    $fStart = $start = input($_POST, 'start_time');
    $fEnd   = $end   = input($_POST, 'end_time');
    // How many players share the price (1 = the customer pays it all).
    $players = $fPlayers = $groups ? max(1, min(GROUP_MAX_PLAYERS, (int)($_POST['players'] ?? 1))) : 1;
    // Every week for N weeks (1 = just this date). One payer only, for now.
    $weeks = $fWeeks = $weekly ? max(1, min(WEEKLY_MAX_WEEKS, (int)($_POST['weeks'] ?? 1))) : 1;
    $skipTaken = !empty($_POST['skip_taken']);
    // Extras are part of the price: of every week, and of the group's total.
    $picked = extras_from_post($offer, $_POST);
    $xt = extras_total($picked);
    // A coach booked with the court (includes/coaches.php): approved, teaches this sport.
    $coach = null;
    $fCoach = (int)($_POST['coach_id'] ?? 0);
    if ($fCoach && coaches_ready($conn)) {
        $coach = coach_find($conn, $fCoach, true);
        if (!$coach || !in_array($court['sport_type'], explode(',', $coach['sports']), true)) $coach = null;
    }

    // One shared rule set, so this page and edit_booking.php cannot drift apart
    // again. (They had: only this one refused dates in the past.)
    $error = validate_slot($date, $start, $end);
    if ($error === '' && $fCoach && !$coach) $error = __('That coach can\'t be booked now. Choose another coach, or none.');
    if ($error === '' && $weeks > 1 && $players > 1) {
        $error = __('A weekly booking is paid by one person. Choose "Just me", or book the group one week at a time.');
    }

    // A group needs time for the friends to pay before the game.
    $payBy = null;
    if ($error === '' && $players > 1) {
        $payBy = group_pay_by(new DateTimeImmutable(), new DateTimeImmutable($date . ' ' . normalize_time($start)));
        if ($payBy === null) {
            $error = __('A group booking needs at least :minutes minutes before the game for friends to pay. Book it for yourself, or pick a later time.',
                        ['minutes' => GROUP_CLOSE_BEFORE_START_MINUTES + GROUP_MIN_PAY_MINUTES]);
        }
    }

    if ($error === '') {
        $start = normalize_time($start);
        $end   = slot_end($start, $end);      // past 24:00 when it ends after midnight (includes/slots.php)

        // Checking "is this slot free?" and then inserting are two separate
        // trips to the database. Two customers booking the same court at the
        // same moment could both be told the slot was free. Doing both inside
        // one transaction, with the check locking the rows (and the gap where a
        // conflicting row would go), makes the second one wait and then lose.
        $conn->begin_transaction();
        try {
            // A slot is taken if there's a confirmed booking, OR a still-fresh
            // pending one someone is paying for right now, OR the owner closed
            // it (booked by phone or at the door). Pending holds older than
            // PENDING_HOLD_MINUTES are ignored, so an abandoned checkout never
            // locks a slot forever. One test for the whole site: slot_clash()
            // in includes/slots.php, across midnight too.
            // Every date asked for: one, or each week of a weekly booking.
            $dates = $weeks > 1
                ? series_dates($date, $weeks, (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'))
                : [$date];
            $free = []; $busy = []; $why = '';
            $cf = $coach ? coach_fee($coach, $start, $end) : 0.0;      // the coach's fee, each date
            foreach ($dates as $d) {
                $clash = slot_clash($conn, $courtId, $d, $start, $end, ['lock' => true]);
                if ($clash === '' && $coach && coach_busy($conn, (int)$coach['coach_id'], $d, $start, $end)) $clash = 'coach';
                if ($clash === '') { $free[] = $d; continue; }
                $busy[] = $d; $why = $why ?: $clash;
            }
            $taken = $weeks > 1 ? ($busy && !$skipTaken) || count($free) < 2 : (bool)$busy;

            // This customer's unpaid holds that are still holding a slot.
            $mine = $conn->prepare(
                "SELECT COUNT(DISTINCT " . series_hold_key() . ") AS n FROM bookings
                 WHERE user_id = ? AND status = 'pending'
                   AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE"
            );
            $mine->bind_param("i", $_SESSION['user_id']);
            $mine->execute();
            $holds = (int)$mine->get_result()->fetch_assoc()['n'];

            if ($holds >= MAX_PENDING_HOLDS) {
                $conn->rollback();
                $error = __('You already have :count unpaid bookings waiting. Pay for one in My Bookings, or wait :minutes minutes for them to lapse, before booking another.',
                            ['count' => $holds, 'minutes' => PENDING_HOLD_MINUTES]);
            } elseif ($why === 'hours') {
                // Outside the opening hours (every week of a weekly booking falls on the same day).
                $conn->rollback();
                $error = hours_message(court_week($conn, $courtId), $date);
            } elseif ($taken && $weeks > 1) {
                $conn->rollback();
                $error = count($free) < 2
                    ? __('Fewer than two of those weeks are free, so there is no weekly booking to make. Book the free date on its own, or pick another time.')
                    : __('These weeks are already booked: :dates. Tick "Skip the weeks that are taken" to book the other :count.',
                         ['dates' => implode(', ', array_map('ltr_isolate', $busy)), 'count' => count($free)]);
            } elseif ($taken) {
                $conn->rollback();
                $error = $why === 'coach' ? __('The coach is booked at that time. Pick another time or another coach.') : slot_clash_message($why);
                if ($groups && $why === 'booked') $offerWait = ['date' => $date, 'start' => $start, 'end' => $end];
            } elseif ($weeks > 1) {
                // A weekly booking: one pending booking per free week, all in
                // one series, paid in one go (series_pay.php).
                $sum = 0.0;
                foreach ($free as $d) $sum += slot_price($conn, $court, $d, $start, $end) + $xt + $cf;
                $n = count($free);
                $ser = $conn->prepare(
                    "INSERT INTO booking_series (user_id, court_id, start_time, end_time, first_date, weeks, total_price)
                     VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $ser->bind_param("iisssid", $_SESSION['user_id'], $courtId, $start, $end, $free[0], $n, $sum);
                $ser->execute();
                $seriesId = (int)$conn->insert_id;
                $ins = $conn->prepare(
                    "INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status, series_id)
                     VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)"
                );
                foreach ($free as $d) {
                    $p = slot_price($conn, $court, $d, $start, $end) + $xt + $cf;
                    $ins->bind_param("iisssdi", $_SESSION['user_id'], $courtId, $d, $start, $end, $p, $seriesId);
                    $ins->execute();
                    $wid = (int)$conn->insert_id;
                    extras_save($conn, $wid, $picked);
                    if ($coach) coach_attach($conn, $wid, (int)$coach['coach_id'], $cf);
                }
                $conn->commit();
                audit('series.created', ['series' => $seriesId, 'court' => $courtId, 'weeks' => $n, 'skipped' => count($busy), 'total' => $sum]);
                redirect('series_pay.php?series=' . $seriesId . '&checkout=1');
            } else {
                // Quiet hours the owner made cheaper are priced in (includes/prices.php).
                $courtPart = slot_price($conn, $court, $date, $start, $end);
                // A free hour that is close: the last-minute price, for one person (includes/lastminute.php).
                $lmOff = $players > 1 ? 0.0 : lastminute_off($courtPart, lastminute_percent($conn, $courtId, $date, $start));
                $total = $courtPart - $lmOff + $xt + $cf;
                // Saved as 'pending' (unpaid). It only becomes 'confirmed' after
                // the payment is verified in payment_callback.php.
                $ins = $conn->prepare(
                    "INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status)
                     VALUES (?, ?, ?, ?, ?, ?, 'pending')"
                );
                $ins->bind_param("iisssd", $_SESSION['user_id'], $courtId, $date, $start, $end, $total);
                $ins->execute();
                $bookingId = $conn->insert_id;
                if ($lmOff > 0) {
                    $lm = $conn->prepare("UPDATE bookings SET last_minute_off = ? WHERE booking_id = ?");
                    $lm->bind_param("di", $lmOff, $bookingId);
                    $lm->execute();
                }
                extras_save($conn, (int)$bookingId, $picked);
                if ($coach) coach_attach($conn, (int)$bookingId, (int)$coach['coach_id'], $cf);
                // A group: the organiser pays their own share first; the
                // friends' link comes after that (includes/groups.php).
                $shareId = $players > 1
                    ? group_create($conn, (int)$bookingId, (int)$_SESSION['user_id'], $players, $total, $payBy)
                    : 0;
                if ($challenge && $shareId) challenge_link_booking($conn, (int)$challenge['challenge_id'], (int)$_SESSION['user_id'], (int)$bookingId);
                $conn->commit();
                audit('booking.created', ['booking' => (int)$bookingId, 'court' => $courtId, 'total' => $total, 'players' => $players, 'extras' => $xt]);
                if ($groups) waitlist_booked($conn, (int)$_SESSION['user_id'], $courtId, $date, $start, $end);

                // Hand off to payment. Refreshing the booking page can't now
                // double-book, because the slot is already held as pending.
                redirect($shareId ? 'group_pay.php?share=' . $shareId : 'pay.php?booking_id=' . $bookingId);
            }
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            throw $e;
        }
    }
}

if (!$court) {
    // no court found -> show a message page
    $content = view('partials/message.html', [
        'body' => alert_error(raw(e(__('Court not found or unavailable.')) . ' <a href="courts.php">' . e(__('Back to courts')) . '</a>')),
    ]);
} else {
    $alerts = take_flash()->html;
    if ($error) $alerts .= alert_error($error)->html;
    if ($gone) $alerts .= alert_error($gone)->html;

    $playersField = '';
    if ($groups) {
        $opts = '<option value="1"' . ($fPlayers === 1 ? ' selected' : '') . '>' . e(__('Just me, I pay it all')) . '</option>';
        for ($n = GROUP_MIN_PLAYERS; $n <= GROUP_MAX_PLAYERS; $n++) {
            $opts .= '<option value="' . $n . '"' . ($fPlayers === $n ? ' selected' : '') . '>'
                   . e(__('Split between :count players', ['count' => $n])) . '</option>';
        }
        $playersField = view('partials/players_field.html', ['options' => raw($opts)])->html;
    }
    $waitlist = $offerWait ? view('partials/waitlist_offer.html', [
        'csrf'     => csrf_field(),
        'court_id' => $court['court_id'],
        'date'     => $offerWait['date'],
        'start'    => clock($offerWait['start']),
        'end'      => clock($offerWait['end']),
        'time'     => time_range($offerWait['start'], $offerWait['end']),
    ])->html : '';

    $rules = court_price_rules($conn, (int)$court['court_id']);
    $week  = court_week($conn, (int)$court['court_id']);
    $content = view('booking.html', [
        'price_rules' => raw(price_rules_html($rules, (float)$court['price_per_hour']) . lastminute_note_html($conn, $courtId)),
        'lm_json'     => json_encode(court_last_minute($conn, $courtId) ? ['pct' => LAST_MINUTE_PERCENT, 'mins' => LAST_MINUTE_MINUTES, 'now' => time() * 1000, 'tz' => (int)date('Z')] : null),
        'amenities'   => raw(amenities_ready($conn) ? amenities_badges_html(['is_covered' => amenities_of($conn, $courtId)['covered'], 'has_ac' => amenities_of($conn, $courtId)['ac']]) : ''),
        'hours'       => raw(hours_today_html($week) . hours_week_html($week)),
        'hours_json'  => hours_json($week),
        'rules_json'  => json_encode(array_map(fn($r) => ['d' => $r['days'], 's' => substr($r['start_time'], 0, 5),
                                                          'e' => substr($r['end_time'], 0, 5), 'p' => (float)$r['price_per_hour']], $rules)),
        'sport'    => __($court['sport_type']),
        'name'     => $court['name'],
        'location' => $court['location'],
        'price'    => number_format((float)$court['price_per_hour'], 0),
        'rate'     => $court['price_per_hour'],
        'court_id' => $court['court_id'],
        'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
        'alerts'   => raw($alerts),
        'csrf'     => csrf_field(),
        'f_date'   => valid_date($fDate) ? $fDate : '',
        'f_start'  => valid_time($fStart) ? substr($fStart, 0, 5) : '',
        'f_end'    => valid_time($fEnd) ? substr($fEnd, 0, 5) : '',
        'players_field' => raw($playersField),
        'weeks_field'   => raw($weekly ? view('partials/weeks_field.html', ['options' => raw(implode('', array_map(
            fn($n) => '<option value="' . $n . '"' . ($fWeeks === $n ? ' selected' : '') . '>'
                    . e($n === 1 ? __('Just this date') : __('Every week, for :count weeks', ['count' => $n])) . '</option>',
            array_merge([1], series_week_choices()))))])->html : ''),
        'waitlist' => raw($waitlist),
        'challenge'=> raw($challenge ? '<input type="hidden" name="challenge" value="' . (int)$challenge['challenge_id'] . '"><p class="group-open">'
                          . e(__('Challenge: :home v :away. Booked for both teams\' :count players; each pays their share.',
                                 ['home' => $challenge['home_name'], 'away' => $challenge['away_name'], 'count' => $fPlayers])) . '</p>' : ''),
        'extras_field' => raw(extras_field_html($offer, isPost() ? $_POST : [])
                              . coach_field_html(coaches_for_sport($conn, $court['sport_type'], district_of($court['location'])), (int)($_POST['coach_id'] ?? $_GET['coach'] ?? 0))),
        'policy'   => checkout_policy_html(0, null, 'booking'),
    ]);
}

render_page('Book a court', $content);
