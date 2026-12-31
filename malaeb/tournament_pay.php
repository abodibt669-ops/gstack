<?php
// tournament_pay.php — pay a team's entry fee (Moyasar, or the test checkout).
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$teamId = (int)($_GET['team'] ?? 0);
$stmt = tournaments_ready($conn) ? $conn->prepare(
    "SELECT x.team_id, x.tournament_id, x.team_name, x.status,
            x.created_at <= NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS lapsed
     FROM tournament_teams x WHERE x.team_id = ? AND x.captain_id = ?") : null;
$team = null;
if ($stmt) { $stmt->bind_param("ii", $teamId, $_SESSION['user_id']); $stmt->execute(); $team = $stmt->get_result()->fetch_assoc(); }
$t = $team ? tournament_find($conn, (int)$team['tournament_id']) : null;
if (!$team || !$t) { flash('error', __('Booking not found.')); redirect('tournaments.php'); }
$back = 'tournament.php?id=' . (int)$t['tournament_id'];
if ($team['status'] === 'paid') { flash('success', __('Your team is already paid for.')); redirect($back); }
if (!PAYMENTS_AVAILABLE) { flash('error', __('Online payment is temporarily unavailable. Please try again later.')); redirect($back); }
if ($team['status'] !== 'pending' || (int)$team['lapsed'] === 1 || !tournament_open($t, new DateTimeImmutable())) {
    $x = $conn->prepare("UPDATE tournament_teams SET status = 'cancelled' WHERE team_id = ? AND status = 'pending'");
    $x->bind_param("i", $teamId);
    $x->execute();
    flash('error', __('This payment can no longer be made. Register the team again if there is still a place.'));
    redirect($back);
}
$desc = __('Tournament') . ' — ' . $t['name'] . ' — ' . $team['team_name'] . ' (' . ltr_isolate($t['play_date']) . ')';
if (PAYMENTS_MODE !== 'live' && !empty($_GET['checkout'])) {
    render_page('Checkout', view('pay.html', [
        'desc' => $desc, 'amount' => halalas_label((int)$t['fee_halalas']),
        'action' => 'tournament_callback.php?team=' . $teamId, 'ref_name' => 'team', 'ref_id' => $teamId,
        'policy' => checkout_policy_html(0, null, 'tournament'), 'csrf' => csrf_field(),
    ]));
    return;
}
$invoice = moyasar_create_invoice((int)$t['fee_halalas'], $desc, payment_url_to('tournament_callback.php', ['team' => $teamId]),
                                  $teamId, 'tournament_pay.php?team=' . $teamId . '&checkout=1', 'team_' . $teamId);
if (!$invoice['ok']) { flash('error', __('Could not start payment right now. Please try again.')); redirect($back); }
$up = $conn->prepare("UPDATE tournament_teams SET invoice_ref = ? WHERE team_id = ? AND captain_id = ?");
$up->bind_param("sii", $invoice['id'], $teamId, $_SESSION['user_id']);
$up->execute();
redirect($invoice['url']);
