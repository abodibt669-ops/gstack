<?php
// series_pay.php — pay for a fixed weekly booking, every week in one go.
// The same two modes as pay.php (Moyasar invoice, or the local test checkout).
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$seriesId = (int)($_GET['series'] ?? 0);
$s = series_ready($conn) ? series_find($conn, $seriesId, (int)$_SESSION['user_id']) : null;
if (!$s) {
    flash('error', __('Booking not found.'));
    redirect('my_bookings.php');
}
if ($s['status'] === 'confirmed') {
    flash('success', __('This booking is already paid.'));
    redirect('my_bookings.php');
}
if ($s['status'] !== 'pending') {
    flash('error', __('This booking can no longer be paid.'));
    redirect('my_bookings.php');
}
if (!PAYMENTS_AVAILABLE) {
    flash('error', __('Online payment is temporarily unavailable. Please try again later.'));
    redirect('my_bookings.php');
}
// Same hold as a single booking: after PENDING_HOLD_MINUTES the weeks are
// released and the customer books again.
if ((int)$s['lapsed'] === 1) {
    series_stop($conn, $seriesId, (int)$_SESSION['user_id'], 'cancelled');
    audit('series.unpaid_hold_expired', ['series' => $seriesId]);
    waitlist_sweep($conn, (int)$s['court_id']);
    flash('error', __('Your hold on this time ran out after :minutes minutes without payment, so the booking was cancelled and nothing was charged. Book the time again if it is still free.',
                     ['minutes' => PENDING_HOLD_MINUTES]));
    redirect('my_bookings.php');
}

$n = $conn->prepare("SELECT COUNT(*) AS n FROM bookings WHERE series_id = ? AND status = 'pending'");
$n->bind_param("i", $seriesId);
$n->execute();
$weeks = (int)$n->get_result()->fetch_assoc()['n'];
$description = __('Weekly booking') . ' — ' . __($s['sport_type']) . ' — ' . $s['court_name'] . ' ('
             . __(':count weeks', ['count' => $weeks]) . ', ' . ltr_isolate(clock($s['start_time']) . '–' . clock($s['end_time'])) . ')';
// Extras come with every week.
$fw = $conn->prepare("SELECT MIN(booking_id) AS b FROM bookings WHERE series_id = ?");
$fw->bind_param("i", $seriesId);
$fw->execute();
$xl = extras_label(booking_extras($conn, (int)($fw->get_result()->fetch_assoc()['b'] ?? 0)));
if ($xl !== '') $description .= ' — ' . __(':list each week', ['list' => $xl]);
$credit = credit_offer($conn, (int)$_SESSION['user_id'], 'series', $seriesId, payment_amount_halalas($s['total_price']));
$amount = payment_amount_halalas($s['total_price']) - $credit;

if (PAYMENTS_MODE !== 'live' && !empty($_GET['checkout'])) {
    render_page('Checkout', view('pay.html', [
        'desc' => $description, 'amount' => halalas_label($amount),
        'action' => 'series_callback.php?series=' . $seriesId, 'ref_name' => 'series', 'ref_id' => $seriesId,
        'policy' => checkout_policy_html($credit, null, 'series', credit_kind_applied($conn, 'series', $seriesId)),
        'csrf' => csrf_field(),
    ]));
    return;
}
$invoice = moyasar_create_invoice($amount, $description, payment_url_to('series_callback.php', ['series' => $seriesId]),
                                  $seriesId, 'series_pay.php?series=' . $seriesId . '&checkout=1', 'series_' . $seriesId);
if (!$invoice['ok']) {
    flash('error', __('Could not start payment right now. Please try again.'));
    redirect('my_bookings.php');
}
$up = $conn->prepare("UPDATE booking_series SET invoice_ref = ? WHERE series_id = ? AND user_id = ?");
$up->bind_param("sii", $invoice['id'], $seriesId, $_SESSION['user_id']);
$up->execute();
redirect($invoice['url']);
