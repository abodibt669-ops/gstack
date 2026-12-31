<?php
// block.php — block or report a player (includes/social.php). POST only.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!social_ready($conn) || !isPost()) redirect('player.php');
csrf_check();
$me = (int)$_SESSION['user_id'];
$other = (int)($_POST['user_id'] ?? 0);
if (input($_POST, 'action') === 'block') {
    block_player($conn, $me, $other);
    flash('success', __('Blocked. You will not see each other in lists, invites or challenges. You can unblock from Friends.'));
    redirect('friends.php');
}
$why = report_player($conn, $me, $other, input($_POST, 'reason'), input($_POST, 'note'));
$why === '' ? flash('success', __('Thank you. Wagti will look at your report. The player is not told who reported them.')) : flash('error', $why);
redirect('player.php?id=' . $other);
