<?php
// friends.php — friends (only after playing together, and only with a yes),
// requests, players you played with, and who you blocked. See includes/social.php.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!social_ready($conn)) redirect('player.php');
$me = (int)$_SESSION['user_id'];

if (isPost()) {
    csrf_check();
    $other = (int)($_POST['user_id'] ?? 0);
    $why = match (input($_POST, 'action')) {
        'add'     => friend_request($conn, $me, $other),
        'accept'  => friend_answer($conn, $me, $other, true),
        'decline' => friend_answer($conn, $me, $other, false),
        'remove'  => (friend_remove($conn, $me, $other) ?? ''),
        'unblock' => (unblock_player($conn, $me, $other) ?? ''),
        'invite'  => invite_to_game($conn, $me, $other, (int)($_POST['group_id'] ?? 0)),
        default   => __('Something went wrong. Please try again.'),
    };
    $why === '' ? flash('success', match (input($_POST, 'action')) {
        'add' => __('Request sent. You are friends once they say yes.'), 'accept' => __('You are friends now.'),
        'invite' => __('Invite sent: a text and a note on their screen.'), default => __('Done.'),
    }) : flash('error', $why);
    redirect(match (input($_POST, 'back')) { 'card' => 'player.php?id=' . $other, 'nearby' => 'nearby.php', default => 'friends.php' });
}

$lists = friend_lists($conn, $me);
$games = my_open_games($conn, $me);
$link  = fn(array $p) => '<a href="player.php?id=' . $p['user_id'] . '"><bdi>' . e($p['first_name']) . '</bdi></a>';
$btn   = fn(string $action, int $uid, string $label, string $cls = 'btn btn-dark btn-sm', string $confirm = '')
         => post_button('friends.php', ['action' => $action, 'user_id' => $uid], $label, $cls, $confirm)->html;
$inviteForm = function (int $uid) use ($games): string {
    if (!$games) return '';
    $opts = '';
    foreach ($games as $g) {
        $opts .= '<option value="' . (int)$g['group_id'] . '">' . e(__($g['sport_type']) . ' · ' . $g['booking_date'] . ' ' . substr($g['start_time'], 0, 5)) . '</option>';
    }
    return view('partials/invite_game_form.html', ['csrf' => csrf_field(), 'user_id' => $uid, 'options' => raw($opts), 'back' => 'friends'])->html;
};

$rows = fn(array $list, callable $acts) => implode('', array_map(fn($p) => '<li class="people-row"><span class="people-name">' . $link($p) . '</span><span class="people-act">' . $acts($p) . '</span></li>', $list));

$received = $rows($lists['received'], fn($p) => $btn('accept', $p['user_id'], __('Accept'), 'btn btn-primary btn-sm') . $btn('decline', $p['user_id'], __('Decline'), 'btn btn-outline btn-sm'));
$friends  = $rows($lists['friends'], fn($p) => $inviteForm($p['user_id']) . $btn('remove', $p['user_id'], __('Remove'), 'btn btn-outline btn-sm', __('Remove this friend?')));
$sent     = $rows($lists['sent'], fn($p) => '<span class="muted">' . e(__('Waiting for a yes')) . '</span>' . $btn('remove', $p['user_id'], __('Withdraw'), 'btn btn-outline btn-sm'));
$known = array_merge(array_column($lists['friends'], 'user_id'), array_column($lists['received'], 'user_id'), array_column($lists['sent'], 'user_id'), blocked_ids($conn, $me));
$playedList = [];
foreach (played_with($conn, $me) as $r) {
    if (in_array((int)$r['user_id'], $known, true)) continue;
    $u = player_card($conn, (int)$r['user_id']);
    if ($u) $playedList[] = ['user_id' => (int)$r['user_id'], 'first_name' => $u['first_name']];
}
$played  = $rows($playedList, fn($p) => $btn('add', $p['user_id'], __('Add friend'), 'btn btn-primary btn-sm'));
$blocked = $rows(blocked_list($conn, $me), fn($p) => $btn('unblock', $p['user_id'], __('Unblock'), 'btn btn-outline btn-sm'));

$section = fn(string $title, string $rows, string $empty = '') => $rows !== '' || $empty !== ''
    ? '<h2 class="section-title section-title-sm section-gap">' . e($title) . '</h2><ul class="people-list">' . ($rows ?: '<li class="muted">' . e($empty) . '</li>') . '</ul>' : '';

render_page('Friends', view('friends.html', [
    'alerts'   => take_flash(),
    'received' => raw($section(__('Asking to be your friend'), $received)),
    'friends'  => raw($section(__('My friends'), $friends, __('No friends yet. After a game, add the players you played with.'))),
    'sent'     => raw($section(__('Waiting for an answer'), $sent)),
    'played'   => raw($section(__('Played with you recently'), $played)),
    'blocked'  => raw($section(__('Blocked'), $blocked)),
    'games'    => $games ? '' : __('To invite a friend to play, book a court for several players first: your games with open places show here.'),
]));
