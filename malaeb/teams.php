<?php
// teams.php — my teams, invites to teams, and making a team (includes/teams.php).
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!social_ready($conn)) redirect('player.php');
$me = (int)$_SESSION['user_id'];
$error = '';

if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');
    if ($action === 'create') {
        [$tid, $error] = team_create($conn, $me, input($_POST, 'name'), input($_POST, 'sport'));
        if ($tid) { flash('success', __('Team made. Invite your friends from its page.')); redirect('team.php?id=' . $tid); }
    } elseif (in_array($action, ['join', 'decline'], true) && ($t = team_find($conn, (int)($_POST['team_id'] ?? 0)))) {
        team_answer($conn, $t, $me, $action === 'join');
        flash('success', $action === 'join' ? __('You are in the team.') : __('Done.'));
        redirect($action === 'join' ? 'team.php?id=' . (int)$t['team_id'] : 'teams.php');
    }
}

$rows = '';
foreach (my_teams($conn, $me) as $t) {
    $lvl = team_level_of($conn, $t);
    $rows .= '<li class="people-row" data-sport="' . e($t['sport']) . '"><span class="people-name"><a href="team.php?id=' . (int)$t['team_id'] . '"><bdi>' . e($t['name']) . '</bdi></a> <span class="muted">'
           . e(__($t['sport']) . ' · ' . __($t['district'])) . '</span></span><span class="people-level">' . ($lvl ?? '–') . '</span><span class="people-act">'
           . ($t['my_status'] === 'invited'
               ? post_button('teams.php', ['action' => 'join', 'team_id' => (int)$t['team_id']], __('Join'), 'btn btn-primary btn-sm')->html
                 . post_button('teams.php', ['action' => 'decline', 'team_id' => (int)$t['team_id']], __('Decline'), 'btn btn-outline btn-sm')->html
               : ((int)$t['captain_id'] === $me ? '<span class="muted">' . e(__('Captain')) . '</span>' : ''))
           . '</span></li>';
}
if ($rows === '') $rows = '<li class="muted">' . e(__('No team yet. Make one and invite your friends.')) . '</li>';
$opts = ''; foreach (SPORTS as $s) $opts .= '<option value="' . e($s) . '"' . (input($_POST, 'sport') === $s ? ' selected' : '') . '>' . e(__($s)) . '</option>';

render_page('My teams', view('teams.html', [
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'rows'   => raw($rows),
    'sports' => raw($opts),
    'name'   => input($_POST, 'name'),
    'csrf'   => csrf_field(),
    'rule'   => __('A team plays one sport for your district. Its level is the average of its players\' levels. Challenge teams at a level close to yours; a win counts once both captains confirm it, and moves your team up the district\'s team ranking.'),
]));
