<?php
// tournament_callback.php — verify a team's entry fee, then count the team in.
// The payment is read back and checked against the team's invoice; the place
// is checked again, so a full tournament never takes one team too many.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$teamId = (int)($_GET['team'] ?? $_POST['team'] ?? 0);
$stmt = tournaments_ready($conn) ? $conn->prepare("SELECT team_id, tournament_id, status, invoice_ref FROM tournament_teams WHERE team_id = ? AND captain_id = ?") : null;
$team = null;
if ($stmt) { $stmt->bind_param("ii", $teamId, $_SESSION['user_id']); $stmt->execute(); $team = $stmt->get_result()->fetch_assoc(); }
$t = $team ? tournament_find($conn, (int)$team['tournament_id']) : null;
if (!$team || !$t) { flash('error', __('Booking not found.')); redirect('tournaments.php'); }
$back = 'tournament.php?id=' . (int)$t['tournament_id'];
if ($team['status'] === 'paid') { flash('success', __('Your team is already paid for.')); redirect($back); }

if (PAYMENTS_MODE !== 'live') {
    csrf_check();
    $paymentId = 'sim_' . (input($_POST, 'outcome') === 'paid' ? 'paid' : 'failed') . '_team_' . $teamId;
} else {
    $paymentId = input($_GET, 'id');
}
$result = moyasar_verify_payment($paymentId, (int)$t['fee_halalas'], (string)($team['invoice_ref'] ?? ''));
if (!$result['paid']) {
    $suspicious = in_array($result['reason'], ['wrong_invoice', 'unbound_payment', 'amount_mismatch'], true);
    audit($suspicious ? 'payment.rejected_suspicious' : 'payment.failed', ['team' => $teamId, 'reason' => $result['reason']]);
    flash('error', __('Payment was not completed. You can try again from the tournament page.'));
    redirect($back);
}

$conn->begin_transaction();
try {
    $lock = $conn->prepare("SELECT status FROM tournaments WHERE tournament_id = ? FOR UPDATE");
    $lock->bind_param("i", $t['tournament_id']);
    $lock->execute();
    $open = $lock->get_result()->fetch_assoc()['status'] === 'open';
    $c = $conn->prepare("SELECT COUNT(*) AS n FROM tournament_teams WHERE tournament_id = ? AND status = 'paid'");
    $c->bind_param("i", $t['tournament_id']);
    $c->execute();
    $room = (int)$c->get_result()->fetch_assoc()['n'] < (int)$t['max_teams'];
    $st = $open && $room ? 'paid' : 'cancelled';
    $u = $conn->prepare("UPDATE tournament_teams SET status = ?, payment_id = ?, paid_at = IF(? = 'paid', NOW(), NULL) WHERE team_id = ? AND status = 'pending'");
    $u->bind_param("sssi", $st, $result['id'], $st, $teamId);
    $u->execute();
    $conn->commit();
} catch (mysqli_sql_exception $e) {
    $conn->rollback();
    throw $e;
}
audit($st === 'paid' ? 'tournament.team_paid' : 'tournament.paid_but_no_place', ['team' => $teamId, 'payment' => $result['id']]);
$refunded = $st === 'paid' ? 0 : refund_no_place($conn, (int)$_SESSION['user_id'], (string)$result['id'], (int)$t['fee_halalas'], ['team' => $teamId]);
$st === 'paid'
    ? flash('success', __('Payment confirmed — your team is in the tournament. Good luck!'))
    : flash('error', $refunded
        ? __('Your payment came in after the tournament was full or cancelled, so the team is not in. It has been refunded in full.')
        : __('Your payment came in after the tournament was full or cancelled, so the team is not in. The payment is on record.'));
redirect($back);
