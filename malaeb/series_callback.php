<?php
// series_callback.php — verify a weekly booking's payment, then confirm its
// weeks. Same rules as payment_callback.php: the payment is read back and
// checked against this series' invoice, and every week's slot is checked
// again before it is confirmed.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$seriesId = (int)($_GET['series'] ?? $_POST['series'] ?? 0);
$me = (int)$_SESSION['user_id'];
$s = series_ready($conn) ? series_find($conn, $seriesId, $me) : null;
if (!$s) {
    flash('error', __('Booking not found.'));
    redirect('my_bookings.php');
}
if ($s['status'] !== 'pending') {
    $s['status'] === 'confirmed' ? flash('success', __('This booking is already paid.')) : flash('error', __('This booking can no longer be paid.'));
    redirect('my_bookings.php');
}
if (PAYMENTS_MODE !== 'live') {
    csrf_check();
    $paymentId = 'sim_' . (input($_POST, 'outcome') === 'paid' ? 'paid' : 'failed') . '_series_' . $seriesId;
} else {
    $paymentId = input($_GET, 'id');
}
$result = moyasar_verify_payment($paymentId, payment_amount_halalas($s['total_price']) - credit_amount($conn, 'series', $seriesId),
                                 (string)($s['invoice_ref'] ?? ''));
if (!$result['paid']) {
    $suspicious = in_array($result['reason'], ['wrong_invoice', 'unbound_payment', 'amount_mismatch'], true);
    audit($suspicious ? 'payment.rejected_suspicious' : 'payment.failed', ['series' => $seriesId, 'reason' => $result['reason']]);
    flash('error', __('Payment was not completed. You can try again from My Bookings.'));
    redirect('my_bookings.php');
}

$conn->begin_transaction();
try {
    $weeks = $conn->prepare("SELECT booking_id, court_id, booking_date, start_time, end_time FROM bookings WHERE series_id = ? AND status = 'pending' FOR UPDATE");
    $weeks->bind_param("i", $seriesId);
    $weeks->execute();
    $taken = 0; $kept = 0; $takenIds = []; $keptIds = [];
    foreach ($weeks->get_result()->fetch_all(MYSQLI_ASSOC) as $w) {
        $chk = $conn->prepare(
            "SELECT COUNT(*) AS n FROM bookings
             WHERE court_id = ? AND booking_date = ? AND start_time < ? AND end_time > ?
               AND booking_id <> ? AND (series_id IS NULL OR series_id <> ?) AND " . slot_busy() . " FOR UPDATE"
        );
        $chk->bind_param("isssii", $w['court_id'], $w['booking_date'], $w['end_time'], $w['start_time'], $w['booking_id'], $seriesId);
        $chk->execute();
        $clash = (int)$chk->get_result()->fetch_assoc()['n'] > 0;
        $set = $clash ? 'cancelled' : 'confirmed';
        $up = $conn->prepare("UPDATE bookings SET status = ?, payment_id = ? WHERE booking_id = ?");
        $up->bind_param("ssi", $set, $result['id'], $w['booking_id']);
        $up->execute();
        $clash ? $taken++ : $kept++;
        $clash ? $takenIds[] = (int)$w['booking_id'] : $keptIds[] = (int)$w['booking_id'];
    }
    $st = $kept > 0 ? 'confirmed' : 'cancelled';
    $u = $conn->prepare("UPDATE booking_series SET status = ?, payment_id = ? WHERE series_id = ?");
    $u->bind_param("ssi", $st, $result['id'], $seriesId);
    $u->execute();
    $conn->commit();
} catch (mysqli_sql_exception $e) {
    $conn->rollback();
    throw $e;
}
audit($taken ? 'series.paid_but_weeks_taken' : 'series.confirmed', ['series' => $seriesId, 'kept' => $kept, 'taken' => $taken, 'payment' => $result['id']]);
// Weeks taken meanwhile: their part of the payment comes back in full. The
// weeks kept may give someone who cancelled that time late their other half.
$back = 0;
foreach ($takenIds as $wid) {
    foreach (booking_paid_parts($conn, $wid) as $p) {
        $back += refund_no_place($conn, $p['user'], $p['payment'], $p['paid'], ['booking' => $wid]);
    }
}
if ($kept) credit_use($conn, 'series', $seriesId);
foreach ($keptIds as $wid) refund_rebooked($conn, $wid);
$taken
    ? flash('error', $back
        ? __(':taken of the weeks were taken while your payment was processing; the other :kept are booked. :amount SAR for the weeks taken is refunded.', ['taken' => $taken, 'kept' => $kept, 'amount' => halalas_label($back)])
        : __(':taken of the weeks were taken while your payment was processing; the other :kept are booked. The payment is on record.', ['taken' => $taken, 'kept' => $kept]))
    : flash('success', __('Payment confirmed — your court is booked every week. See you on the pitch!'));
redirect('my_bookings.php');
