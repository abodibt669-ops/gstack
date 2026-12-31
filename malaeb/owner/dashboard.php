<?php
// owner/dashboard.php — a court owner's home: their courts, upcoming bookings
// and what they've earned. Every query is scoped to owner_id, so an owner can
// only ever see their own numbers.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$isAdmin = isAdmin();
$ownerId = (int)$_SESSION['user_id'];

// The court calls a booking off (the court itself, weather or a fault): whoever
// paid is refunded in full by the refund policy (includes/refunds.php).
if (isPost() && input($_POST, 'action') === 'court_cancel' && refunds_ready($conn)) {
    csrf_check();
    court_cancel_post($conn, $isAdmin ? 0 : $ownerId);
    redirect('dashboard.php');
}

// --- headline numbers -------------------------------------------------
// Revenue counts confirmed bookings only: a pending hold is unpaid, and
// counting it would show an owner money that may never arrive.
$scope  = $isAdmin ? '' : ' AND c.owner_id = ?';
// A coach's fee is part of what the customer paid but is the coach's (includes/coaches.php).
$coachFees = coaches_ready($conn) ? '(SELECT COALESCE(SUM(bc.fee), 0) FROM booking_coaches bc JOIN bookings b ON b.booking_id = bc.booking_id JOIN courts c ON c.court_id = b.court_id WHERE b.status = \'confirmed\'' . ($isAdmin ? '' : ' AND c.owner_id = ' . (int)$ownerId) . ')' : '0';
$sql = "SELECT
          (SELECT COUNT(*) FROM courts c WHERE 1=1" . ($isAdmin ? '' : ' AND c.owner_id = ?') . ") AS courts,
          (SELECT COUNT(*) FROM bookings b JOIN courts c ON c.court_id = b.court_id
            WHERE b.status = 'confirmed' AND TIMESTAMP(b.booking_date, b.end_time) > NOW()" . $scope . ") AS upcoming,
          (SELECT COALESCE(SUM(b.total_price),0) FROM bookings b JOIN courts c ON c.court_id = b.court_id
            WHERE b.status = 'confirmed'" . $scope . ") - {$coachFees} AS revenue,
          (SELECT COALESCE(SUM(b.total_price),0) FROM bookings b JOIN courts c ON c.court_id = b.court_id
            WHERE b.status = 'confirmed' AND b.payment_id = 'outside'" . $scope . ") AS outside";
$stmt = $conn->prepare($sql);
if (!$isAdmin) {
    $stmt->bind_param("iiii", $ownerId, $ownerId, $ownerId, $ownerId);
}
$stmt->execute();
$s = $stmt->get_result()->fetch_assoc();

// --- their courts -----------------------------------------------------
$sql = "SELECT court_id, name, sport_type, location, price_per_hour, status, is_published
        FROM courts" . ($isAdmin ? '' : ' WHERE owner_id = ?') . " ORDER BY name";
$stmt = $conn->prepare($sql);
if (!$isAdmin) { $stmt->bind_param("i", $ownerId); }
$stmt->execute();
$courts = $stmt->get_result();

$rows = '';
$noHours = [];                     // courts with no opening hours yet: asked to set them
$hoursOn = hours_ready($conn);
while ($c = $courts->fetch_assoc()) {
    if ($hoursOn && !hours_weekly_set(court_week($conn, (int)$c['court_id']))) $noHours[] = $c;
    // An unlisted court still belongs to the owner and is still editable here;
    // it has just been taken off the public listing, so say so plainly rather
    // than leaving them wondering why nobody is booking it.
    $hiddenNote = (int)$c['is_published'] === 1
        ? ''
        : '<span class="badge-hidden">' . e(__('Not visible to players')) . '</span>';

    $rows .= view('owner/court_row.html', [
        'name'     => $c['name'],
        'sport'    => __($c['sport_type']),
        'location' => $c['location'],
        'price'    => number_format((float)$c['price_per_hour'], 0),
        'status'   => __(COURT_STATUSES[$c['status']] ?? $c['status']),
        'status_class' => $c['status'],
        'court_id' => (int)$c['court_id'],
        'hidden_note'  => raw($hiddenNote),
        // Last-minute price on or off (includes/lastminute.php).
        'deal_button'  => raw(lastminute_ready($conn) ? post_button('deal.php', ['court_id' => (int)$c['court_id']],
                              court_last_minute($conn, (int)$c['court_id']) ? __('Last-minute price: on') : __('Last-minute price: off'),
                              court_last_minute($conn, (int)$c['court_id']) ? 'btn btn-primary btn-sm' : 'btn btn-outline btn-sm',
                              court_last_minute($conn, (int)$c['court_id']) ? __('Turn off the last-minute price for this court?')
                                  : __('Turn on? A free hour that starts within :mins minutes will cost :pct% less, and nearby players who asked are told.', ['mins' => LAST_MINUTE_MINUTES, 'pct' => LAST_MINUTE_PERCENT]))->html : ''),
    ])->html;
}
if ($rows === '') {
    $rows = '<tr><td colspan="5" class="muted">' . e(__('No courts yet — add your first one to start taking bookings.')) . '</td></tr>';
}

// --- upcoming bookings on their courts --------------------------------
$manual = manual_ready($conn);
$guestCols = $manual ? 'b.guest_name, b.came_by' : 'NULL AS guest_name, NULL AS came_by';   // one of two fixed strings
$companyCol = companies_ready($conn) ? '(SELECT name FROM companies WHERE company_id = b.company_id) AS company' : 'NULL AS company';
$sql = "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status,
               TIMESTAMP(b.booking_date, b.end_time) <= NOW() AS ended,
               " . group_flag_sql('b') . " AS is_group,
               c.name AS court_name, u.full_name AS player, b.payment_id, b.court_id, {$guestCols}, {$companyCol}
        FROM bookings b
        JOIN courts c ON c.court_id = b.court_id
        JOIN users  u ON u.user_id  = b.user_id
        WHERE (b.booking_date >= CURDATE() OR TIMESTAMP(b.booking_date, b.end_time) > NOW()) AND b.status <> 'cancelled'"
        . ($isAdmin ? '' : ' AND c.owner_id = ?') .
      " ORDER BY b.booking_date, b.start_time LIMIT 25";
$stmt = $conn->prepare($sql);
if (!$isAdmin) { $stmt->bind_param("i", $ownerId); }
$stmt->execute();
$bk = $stmt->get_result();

$bookingRows = '';
$refunds = refunds_ready($conn);
while ($b = $bk->fetch_assoc()) {
    $cancellable = $refunds && (int)$b['ended'] === 0 && ($b['status'] === 'confirmed' || ($b['status'] === 'pending' && (int)$b['is_group'] === 1));
    // Taken by phone or WhatsApp (includes/manual.php): the customer's name,
    // and cancelled on the Add a booking page.
    $outside = $manual && $b['payment_id'] === 'outside';
    $bookingRows .= view('owner/booking_row.html', [
        'actions' => raw($outside && (int)$b['ended'] === 0
            ? post_button('manual.php', ['action' => 'cancel', 'booking_id' => $b['booking_id'], 'court_id' => $b['court_id']],
                          __('Cancel'), 'btn btn-danger btn-sm', __('Cancel this booking? The time can then be booked on Wagti.'))->html
            : ($cancellable && !$outside ? court_cancel_form('dashboard.php', (int)$b['booking_id']) : '<span class="muted">-</span>')),
        'extras'  => raw((($xl = extras_label(booking_extras($conn, (int)$b['booking_id']))) !== ''
                         ? '<span class="extras-line">' . e(__('Have ready: :list', ['list' => $xl])) . '</span>' : '')
                         . coach_line_html($conn, (int)$b['booking_id'])
                         . ($b['company'] ? '<span class="tag-outside tag-company">' . e(__('Company: :name', ['name' => $b['company']])) . ' · ' . e(__('monthly invoice')) . '</span>' : '')),
        'court'  => $b['court_name'],
        'player' => $outside ? raw('<bdi>' . e($b['guest_name']) . '</bdi>' . manual_tag_html($b['came_by'])) : $b['player'],
        'date'   => $b['booking_date'],
        'time'   => time_range($b['start_time'], $b['end_time'], '–'),
        'total'  => number_format((float)$b['total_price'], 2),
        'status' => __(ucfirst($b['status'])),
        'status_class' => $b['status'],
    ])->html;
}
if ($bookingRows === '') {
    $bookingRows = '<tr><td colspan="7" class="muted">' . e(__('No upcoming bookings yet.')) . '</td></tr>';
}

$hoursAsk = '';
if ($noHours) {
    $items = '';
    foreach ($noHours as $c) {
        $items .= '<li><bdi>' . e($c['name']) . '</bdi> <a class="btn btn-dark btn-sm" href="hours.php?id=' . (int)$c['court_id'] . '">' . e(__('Set the hours')) . '</a></li>';
    }
    $hoursAsk = view('owner/hours_ask.html', ['items' => raw($items)])->html;
}

$content = view('owner/dashboard.html', [
    'alerts'        => take_flash(),
    'hours_ask'     => raw($hoursAsk),
    'stat_courts'   => (int)$s['courts'],
    'stat_upcoming' => (int)$s['upcoming'],
    'stat_revenue'  => number_format((float)$s['revenue'], 0),
    'stat_outside'  => (float)$s['outside'] > 0 ? __('of which :sar paid outside Wagti', ['sar' => number_format((float)$s['outside'], 0)]) : '',
    'court_rows'    => raw($rows),
    'booking_rows'  => raw($bookingRows),
]);

render_page('My courts', $content, '../');
