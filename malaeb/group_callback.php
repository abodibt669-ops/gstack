<?php
// ============================================================
//  group_callback.php — verify a share's payment, then count it.
//
//  The same two ways in as payment_callback.php (Moyasar's redirect in live
//  mode, the local test checkout's POST in simulate mode), and the same rule:
//  the payment is read back and checked against the invoice made for this
//  share before it counts. group_share_paid() then does the counting, and
//  confirms the booking when the last place is paid.
// ============================================================
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$shareId = (int)($_GET['share'] ?? $_POST['share'] ?? 0);
if (!groups_ready($conn)) redirect('my_bookings.php');

$stmt = $conn->prepare(
    "SELECT share_id, group_id, user_id, amount_halalas, status, invoice_ref
     FROM group_shares WHERE share_id = ? AND user_id = ?"
);
$stmt->bind_param("ii", $shareId, $_SESSION['user_id']);
$stmt->execute();
$share = $stmt->get_result()->fetch_assoc();
$g = $share ? group_find($conn, 'group', (int)$share['group_id']) : null;
if (!$share || !$g) {
    flash('error', __('Booking not found.'));
    redirect('my_bookings.php');
}
$back = 'group.php?t=' . $g['token'];
if ($share['status'] === 'paid') {
    flash('success', __('Your share is already paid.'));
    redirect($back);
}

if (PAYMENTS_MODE !== 'live') {
    csrf_check();
    $outcome   = input($_POST, 'outcome') === 'paid' ? 'paid' : 'failed';
    $paymentId = 'sim_' . $outcome . '_share_' . $shareId;
} else {
    $paymentId = input($_GET, 'id');
}

// What was due: the share, less what the player's points paid (if any).
$due = (int)$share['amount_halalas'];
if (players_ready($conn)) {
    $dq = $conn->prepare("SELECT discount_halalas FROM group_shares WHERE share_id = ?");
    $dq->bind_param("i", $shareId);
    $dq->execute();
    $due -= (int)$dq->get_result()->fetch_assoc()['discount_halalas'];
}
$due -= credit_amount($conn, 'share', $shareId);
$result = moyasar_verify_payment($paymentId, $due, (string)($share['invoice_ref'] ?? ''));
if (!$result['paid']) {
    $suspicious = in_array($result['reason'], ['wrong_invoice', 'unbound_payment', 'amount_mismatch'], true);
    audit($suspicious ? 'payment.rejected_suspicious' : 'payment.failed', ['share' => $shareId, 'reason' => $result['reason']]);
    flash('error', __('Payment was not completed. You can try again from the group booking.'));
    redirect($share['status'] === 'pending' && (int)$g['organizer_id'] === (int)$_SESSION['user_id'] && $g['hold_until'] === null
        ? 'my_bookings.php' : $back);
}

$outcome = group_share_paid($conn, $shareId, $result['id']);
if (in_array($outcome, ['paid', 'confirmed'], true)) credit_use($conn, 'share', $shareId);
match ($outcome) {
    'confirmed' => flash('success', __('Payment confirmed. Everyone has paid, so the court is booked. See you on the pitch!')),
    'paid'      => flash('success', (int)$g['organizer_id'] === (int)$_SESSION['user_id']
                        ? __('Your share is paid. Now send the link below to your friends so they can pay theirs.')
                        : __('Your share is paid. The booking is confirmed once everyone has paid.')),
    'already'   => flash('success', __('Your share is already paid.')),
    'taken'     => flash('error', refunds_ready($conn)
                        ? __('Sorry — that slot was taken while your payment was processing. The group booking was cancelled and everyone who paid is refunded in full.')
                        : __('Sorry — that slot was taken while your payment was processing. The group booking was cancelled.')),
    default     => flash('error', refunds_ready($conn)
                        ? __('Your payment came in after the group was closed, so it does not hold a place. It has been refunded in full.')
                        : __('Your payment came in after the group was closed, so it does not hold a place. It is on record.')),
};
redirect($back);
