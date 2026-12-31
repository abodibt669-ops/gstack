<?php
// group_pay.php — start paying one share of a group booking (the organiser's
// own share, a friend's, or the organiser paying for the places left).
//  - live mode: creates a Moyasar invoice for the share and sends them to it.
//  - simulate mode: shows the local test checkout, as pay.php does.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$shareId = (int)($_GET['share'] ?? 0);
if (!groups_ready($conn)) redirect('my_bookings.php');

$stmt = $conn->prepare(
    "SELECT s.share_id, s.group_id, s.covers, s.amount_halalas, s.status,
            s.created_at <= NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS lapsed
     FROM group_shares s WHERE s.share_id = ? AND s.user_id = ?"
);
$stmt->bind_param("ii", $shareId, $_SESSION['user_id']);
$stmt->execute();
$share = $stmt->get_result()->fetch_assoc();
$g = $share ? group_find($conn, 'group', (int)$share['group_id']) : null;
$back = $g ? 'group.php?t=' . $g['token'] : 'my_bookings.php';

if (!$share || !$g) {
    flash('error', __('Booking not found.'));
    redirect('my_bookings.php');
}
if ($share['status'] === 'paid') {
    flash('success', __('Your share is already paid.'));
    redirect($back);
}
if (!PAYMENTS_AVAILABLE) {
    flash('error', __('Online payment is temporarily unavailable. Please try again later.'));
    redirect($back);
}
// The share keeps its place for PENDING_HOLD_MINUTES, like a pending booking.
// After that the place may have gone to someone else: start again from the
// group page, which hands out a fresh share if a place is still open.
$stage = group_stage($g, new DateTimeImmutable());
if ($share['status'] !== 'pending' || (int)$share['lapsed'] === 1
    || !in_array($stage, ['unpaid', 'collecting', 'organizer'], true)) {
    if ($share['status'] === 'pending') {
        $x = $conn->prepare("UPDATE group_shares SET status = 'cancelled' WHERE share_id = ? AND status = 'pending'");
        $x->bind_param("i", $shareId);
        $x->execute();
    }
    flash('error', __('This payment can no longer be made. Open the group booking to see what is still open.'));
    redirect($stage === 'unpaid' ? 'my_bookings.php' : $back);
}

// Points can pay part of a player's own share (one place, not the organiser
// paying for several). Asked once, before the invoice is made, because the
// invoice is for what is left to pay.
$players = players_ready($conn);
if ($players && (int)$share['covers'] === 1 && empty($_GET['checkout'])) {
    points_award_matches($conn);                 // points from matches just played count too
    $decided = $_SESSION['points_decided'][$shareId] ?? null;
    if (isPost()) {
        csrf_check();
        $use = input($_POST, 'points') === 'use';
        [$pts, $off] = $use ? points_discount(points_available($conn, (int)$_SESSION['user_id'], $shareId), (int)$share['amount_halalas']) : [0, 0];
        $by = $pts ? POINTS_DISCOUNT_PAID_BY : null;
        $u = $conn->prepare("UPDATE group_shares SET points_used = ?, discount_halalas = ?, discount_paid_by = ? WHERE share_id = ? AND status = 'pending'");
        $u->bind_param("iisi", $pts, $off, $by, $shareId);
        $u->execute();
        $_SESSION['points_decided'][$shareId] = true;
        redirect('group_pay.php?share=' . $shareId);
    }
    [$pts, $off] = points_discount(points_available($conn, (int)$_SESSION['user_id'], $shareId), (int)$share['amount_halalas']);
    if ($decided === null && $pts > 0) {
        render_page('Checkout', view('points_choice.html', [
            'sentence' => __('Your share is :share SAR. Your points can take :off SAR off it (:points points), so you pay :left SAR.', [
                'share' => halalas_label((int)$share['amount_halalas']), 'off' => halalas_label($off), 'points' => $pts,
                'left' => halalas_label((int)$share['amount_halalas'] - $off)]),
            'left'   => halalas_label((int)$share['amount_halalas'] - $off),
            'action' => 'group_pay.php?share=' . $shareId,
            'csrf'   => csrf_field(),
        ]));
        return;
    }
}
$d = $players ? $conn->prepare("SELECT discount_halalas, points_used FROM group_shares WHERE share_id = ?") : null;
$disc = 0; $ptsUsed = 0;
if ($d) { $d->bind_param("i", $shareId); $d->execute(); $row = $d->get_result()->fetch_assoc(); $disc = (int)$row['discount_halalas']; $ptsUsed = (int)$row['points_used']; }
$credit = credit_offer($conn, (int)$_SESSION['user_id'], 'share', $shareId, (int)$share['amount_halalas'] - $disc);
$due = (int)$share['amount_halalas'] - $disc - $credit;
$amountLabel = halalas_label($due);
$description = __('Group booking') . ' — ' . __($g['sport_type']) . ' — ' . $g['court_name']
             . ' (' . ltr_isolate($g['booking_date'] . ' ' . clock($g['start_time']) . '–' . clock($g['end_time'])) . ')'
             . ((int)$share['covers'] > 1 ? ' — ' . __(':count places', ['count' => (int)$share['covers']]) : '')
             . (($xl = extras_label(booking_extras($conn, (int)$g['booking_id']))) !== '' ? ' — ' . $xl : '')
             . ($disc ? ' — ' . __(':points points: −:sar SAR', ['points' => $ptsUsed, 'sar' => halalas_label($disc)]) : '');

if (PAYMENTS_MODE !== 'live' && !empty($_GET['checkout'])) {
    render_page('Checkout', view('pay.html', [
        'desc'     => $description,
        'amount'   => $amountLabel,
        'action'   => 'group_callback.php?share=' . $shareId,
        'ref_name' => 'share',
        'ref_id'   => $shareId,
        'policy'   => checkout_policy_html($credit, new DateTimeImmutable($g['booking_date'] . ' ' . $g['start_time']), 'group', credit_kind_applied($conn, 'share', $shareId)),
        'csrf'     => csrf_field(),
    ]));
    return;
}

$callback = payment_url_to('group_callback.php', ['share' => $shareId]);
$invoice  = moyasar_create_invoice($due, $description, $callback, (int)$g['booking_id'],
                                   'group_pay.php?share=' . $shareId . '&checkout=1', 'share_' . $shareId);
if (!$invoice['ok']) {
    flash('error', __('Could not start payment right now. Please try again.'));
    redirect($back);
}
$up = $conn->prepare("UPDATE group_shares SET invoice_ref = ? WHERE share_id = ? AND user_id = ?");
$up->bind_param("sii", $invoice['id'], $shareId, $_SESSION['user_id']);
$up->execute();
redirect($invoice['url']);
