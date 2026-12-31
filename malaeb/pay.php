<?php
// pay.php — start payment for a pending booking.
//  - live mode: creates a Moyasar invoice and sends the customer to it.
//  - simulate mode: shows a local test checkout so the whole flow works
//    without a Moyasar account.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$bookingId = (int)($_GET['booking_id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT b.booking_id, b.court_id, b.total_price, b.status,
            b.booking_date, b.start_time, b.end_time,
            TIMESTAMP(b.booking_date, b.start_time) <= NOW()                    AS started,
            b.created_at <= NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS lapsed,
            c.name AS court_name, c.sport_type
     FROM bookings b JOIN courts c ON c.court_id = b.court_id
     WHERE b.booking_id = ? AND b.user_id = ?"
);
$stmt->bind_param("ii", $bookingId, $_SESSION['user_id']);
$stmt->execute();
$b = $stmt->get_result()->fetch_assoc();

if (!$b) {
    flash('error', __('Booking not found.'));
    redirect('my_bookings.php');
}
if ($b['status'] === 'confirmed') {
    flash('success', __('This booking is already paid.'));
    redirect('my_bookings.php');
}
if ($b['status'] !== 'pending') {
    flash('error', __('This booking can no longer be paid.'));
    redirect('my_bookings.php');
}
// A week of a weekly booking is paid with the rest of its weeks.
if (series_ready($conn)) {
    $sq = $conn->prepare("SELECT series_id FROM bookings WHERE booking_id = ? AND series_id IS NOT NULL");
    $sq->bind_param("i", $b['booking_id']);
    $sq->execute();
    if ($sid = $sq->get_result()->fetch_assoc()['series_id'] ?? null) redirect('series_pay.php?series=' . (int)$sid);
}
// A group booking is paid share by share, from its own page.
if (groups_ready($conn) && ($grp = group_find($conn, 'booking', (int)$b['booking_id']))) {
    redirect('group.php?t=' . $grp['token']);
}

// Payments switched off on this server (see config/payments.php): say so
// plainly instead of showing a checkout that could never succeed.
if (!PAYMENTS_AVAILABLE) {
    flash('error', __('Online payment is temporarily unavailable. Please try again later.'));
    redirect('my_bookings.php');
}

// A pending booking holds its slot for PENDING_HOLD_MINUTES. Once that has
// passed, the slot was released and someone else may have booked it, so a
// payment started now could be for a slot that is no longer this customer's
// (paid, then cancelled, then a refund). The lapsed booking is cancelled
// instead and the customer books again. Not renewed: renewing would let
// anyone keep a slot held for ever by reopening this page every 15 minutes.
// A booking whose time has already come is cancelled the same way.
if ((int)$b['lapsed'] === 1 || (int)$b['started'] === 1) {
    $gone = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ? AND user_id = ? AND status = 'pending'");
    $gone->bind_param("ii", $b['booking_id'], $_SESSION['user_id']);
    $gone->execute();
    audit('booking.unpaid_hold_expired', ['booking' => (int)$b['booking_id']]);
    if (groups_ready($conn)) waitlist_sweep($conn, (int)$b['court_id'], $b['booking_date']);
    flash('error', (int)$b['started'] === 1
        ? __('The time for this booking has passed, so it can no longer be paid. It has been cancelled.')
        : __('Your hold on this time ran out after :minutes minutes without payment, so the booking was cancelled and nothing was charged. Book the time again if it is still free.',
             ['minutes' => PENDING_HOLD_MINUTES]));
    redirect('my_bookings.php');
}

// Any 10% credit (the court cancelled an earlier booking) comes off first.
$credit        = credit_offer($conn, (int)$_SESSION['user_id'], 'booking', (int)$b['booking_id'], payment_amount_halalas($b['total_price']));
$amountHalalas = payment_amount_halalas($b['total_price']) - $credit;
$amountLabel   = halalas_label($amountHalalas);
// The date and time read left to right on the Arabic page too (ltr_isolate).
$description   = __($b['sport_type']) . ' — ' . $b['court_name']
               . ' (' . ltr_isolate($b['booking_date'] . ' '
               . clock($b['start_time']) . '–' . clock($b['end_time'])) . ')'
               . (($xl = extras_label(booking_extras($conn, (int)$b['booking_id']))) !== '' ? ' — ' . $xl : '');

// Simulate-mode local checkout screen (stands in for the Moyasar page).
if (PAYMENTS_MODE !== 'live' && !empty($_GET['checkout'])) {
    $content = view('pay.html', [
        'desc'       => $description,
        'amount'     => $amountLabel,
        'action'     => 'payment_callback.php?booking_id=' . (int)$b['booking_id'],
        'ref_name'   => 'booking_id',
        'ref_id'     => (int)$b['booking_id'],
        'policy'     => checkout_policy_html($credit, new DateTimeImmutable($b['booking_date'] . ' ' . $b['start_time']), 'booking', credit_kind_applied($conn, 'booking', (int)$b['booking_id'])),
        'csrf'       => csrf_field(),
    ]);
    render_page('Checkout', $content);
    return;
}

// Create the invoice. The callback carries our booking_id back; Moyasar adds
// its own ?id=&status= to it after the customer pays.
$callback = payment_url_to('payment_callback.php', ['booking_id' => (int)$b['booking_id']]);
$invoice  = moyasar_create_invoice($amountHalalas, $description, $callback, (int)$b['booking_id']);

if (!$invoice['ok']) {
    flash('error', __('Could not start payment right now. Please try again.'));
    redirect('my_bookings.php');
}

// Record which invoice belongs to this booking. The callback checks the
// payment that comes back against this, so it has to be stored before the
// customer leaves for the payment page.
$up = $conn->prepare("UPDATE bookings SET invoice_ref = ? WHERE booking_id = ? AND user_id = ?");
$up->bind_param("sii", $invoice['id'], $b['booking_id'], $_SESSION['user_id']);
$up->execute();

// Off to the payment page (Moyasar hosted, or our local checkout in simulate).
redirect($invoice['url']);
