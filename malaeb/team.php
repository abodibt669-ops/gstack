<?php
// team.php?id=N — a team: its players and level, inviting friends, and its
// challenges (propose, accept, book, give the result). See includes/teams.php.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!social_ready($conn)) redirect('player.php');
$me = (int)$_SESSION['user_id'];
$t = team_find($conn, (int)($_GET['id'] ?? $_POST['team_id'] ?? 0));
if (!$t) { flash('error', __('That team does not exist.')); redirect('teams.php'); }
$self = 'team.php?id=' . (int)$t['team_id'];
$captain = (int)$t['captain_id'] === $me;
$members = team_members($conn, $t);
$isMember = in_array($me, array_column(array_filter($members, fn($m) => $m['status'] === 'member'), 'user_id'), true);
$error = '';
$scores = leagues_ready($conn);                 // with 018 each captain gives the score
if ($scores) results_expire($conn);

if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');
    if ($action === 'invite') {
        $error = team_invite($conn, $t, $me, (int)($_POST['user_id'] ?? 0));
        if ($error === '') flash('success', __('Invited. They join when they say yes.'));
    } elseif ($action === 'leave') {
        team_answer($conn, $t, $me, false);
        redirect('teams.php');
    } elseif ($action === 'challenge') {
        [$id, $error] = challenge_propose($conn, $t, $me, (int)($_POST['away'] ?? 0), (int)($_POST['court_id'] ?? 0),
                                          input($_POST, 'play_date'), input($_POST, 'start_time'), input($_POST, 'end_time'));
        if ($id) flash('success', __('Challenge sent. Their captain gets a text and answers from their team page.'));
    } elseif (in_array($action, ['accept', 'decline', 'cancel', 'report'], true) && ($ch = challenge_find($conn, (int)($_POST['challenge_id'] ?? 0)))) {
        $error = $action !== 'report' ? challenge_answer($conn, $ch, $me, $action)
               : ($scores ? challenge_report_score($conn, $ch, $me, valid_score(input($_POST, 'home')), valid_score(input($_POST, 'away')))
                          : challenge_report($conn, $ch, $me, input($_POST, 'who')));
        if ($error === '') flash('success', match ($action) {
            'accept' => __('Challenge accepted. Their captain now books the court for both teams.'),
            'report' => $scores ? __('Thanks. The score counts once both captains give the same one.') : __('Thanks. The result counts once both captains say the same.'),
            default  => __('Done.'),
        });
    }
    if ($error === '') redirect($self);
}

// ---- players --------------------------------------------------------------
$plist = '';
foreach ($members as $m) {
    $plist .= '<li class="people-row"><span class="people-name"><a href="player.php?id=' . $m['user_id'] . '"><bdi>' . e($m['first_name']) . '</bdi></a>'
            . ($m['user_id'] === (int)$t['captain_id'] ? ' <span class="muted">· ' . e(__('Captain')) . '</span>' : '')
            . ($m['status'] === 'invited' ? ' <span class="muted">· ' . e(__('invited')) . '</span>' : '') . '</span>'
            . '<span class="people-level">' . ($m['level'] ?? '–') . '</span></li>';
}
$inviteBox = '';
if ($captain && count($members) < TEAM_MAX_MEMBERS) {
    $in = array_column($members, 'user_id');
    $opts = '';
    foreach (friend_lists($conn, $me)['friends'] as $f) if (!in_array($f['user_id'], $in, true)) $opts .= '<option value="' . $f['user_id'] . '">' . e($f['first_name']) . '</option>';
    $inviteBox = $opts !== ''
        ? view('partials/team_invite_form.html', ['action' => $self, 'csrf' => csrf_field(), 'team_id' => (int)$t['team_id'], 'options' => raw($opts)])->html
        : '<p class="form-hint form-hint-start">' . e(__('Invite friends to the team: add the players you play with as friends first.')) . '</p>';
}

// ---- challenges ---------------------------------------------------------------
$when = fn(array $ch) => ltr_isolate($ch['play_date'] . ' ' . substr($ch['start_time'], 0, 5) . '–' . substr($ch['end_time'], 0, 5));
$clist = '';
foreach (team_challenges($conn, (int)$t['team_id']) as $ch) {
    $home = (int)$ch['home_team_id'] === (int)$t['team_id'];
    $btn = fn(string $a, string $label, string $cls, array $extra = []) => post_button($self, ['action' => $a, 'challenge_id' => (int)$ch['challenge_id'], 'team_id' => (int)$t['team_id']] + $extra, $label, $cls)->html;
    $res = challenge_result($ch['home_report'], $ch['away_report']);
    $state = match (true) {
        $ch['result'] !== null => ($ch['result'] === 'draw' ? __('Draw') : (($ch['result'] === 'home') === $home ? __('Won') : __('Lost')))
                                  . ($scores && $ch['home_score'] !== null ? ' · ' . $ch['home_score'] . ' – ' . $ch['away_score'] : ''),
        $ch['status'] === 'no_result' || ($scores && $ch['booking_id'] && challenge_played($conn, $ch)) => result_line($ch, true),
        $ch['status'] === 'proposed' => __('Waiting for an answer'),
        $ch['status'] === 'declined' => __('Declined'),
        $ch['status'] === 'cancelled' => __('Cancelled'),
        $res === 'disputed' => __('The captains disagree: nothing counts until they say the same'),
        $ch['booking_id'] && !challenge_played($conn, $ch) => __('Booked: each player pays their share'),
        $ch['booking_id'] => __('Played: waiting for both captains to give the result'),
        default => __('Accepted: the challenger books the court'),
    };
    $acts = '';
    if ($ch['status'] === 'proposed' && !$home && $captain) $acts .= $btn('accept', __('Accept'), 'btn btn-primary btn-sm') . $btn('decline', __('Decline'), 'btn btn-outline btn-sm');
    if (in_array($ch['status'], ['proposed', 'accepted'], true) && $home && $captain && !$ch['booking_id']) $acts .= $btn('cancel', __('Cancel'), 'btn btn-outline btn-sm');
    if ($ch['status'] === 'accepted' && $home && $captain && !$ch['booking_id']) {
        $acts .= '<a class="btn btn-primary btn-sm" href="booking.php?court_id=' . (int)$ch['court_id'] . '&amp;challenge=' . (int)$ch['challenge_id'] . '">' . e(__('Book the court for both teams')) . '</a>';
    }
    if ($ch['booking_id'] && $isMember && !challenge_played($conn, $ch) && ($g = group_find($conn, 'booking', (int)$ch['booking_id']))) {
        $acts .= '<a class="btn btn-dark btn-sm" href="group.php?t=' . e($g['token']) . '">' . e(__('Pay my share')) . '</a>';
    }
    if ($scores && $captain && $ch['status'] === 'accepted' && challenge_played($conn, $ch)) {
        $acts .= score_form($self, ['team_id' => (int)$t['team_id'], 'action' => 'report', 'challenge_id' => (int)$ch['challenge_id']], $ch, $home ? 'home' : 'away', $ch['home_name'], $ch['away_name']);
    } elseif (!$scores && $captain && challenge_played($conn, $ch) && $ch['result'] === null) {
        $mineSays = $home ? $ch['home_report'] : $ch['away_report'];
        $us = $home ? 'home' : 'away'; $them = $home ? 'away' : 'home';
        foreach ([$us => __('We won'), $them => __('They won'), 'draw' => __('Draw')] as $who => $label) {
            $acts .= $btn('report', $label, $mineSays === $who ? 'btn btn-primary btn-sm' : 'btn btn-outline btn-sm', ['who' => $who]);
        }
    }
    $clist .= view('partials/challenge_row.html', [
        'teams' => raw('<bdi>' . e($ch['home_name']) . '</bdi> ' . e(__('v')) . ' <bdi>' . e($ch['away_name']) . '</bdi>'),
        'where' => raw('<bdi>' . e($ch['court_name']) . '</bdi> · ' . e($when($ch))),
        'state' => $state,
        'acts'  => raw($acts),
    ])->html;
}
if ($clist === '') $clist = '<li class="muted">' . e(__('No challenges yet.')) . '</li>';

// ---- challenge a team -----------------------------------------------------------
$challengeBox = '';
if ($captain) {
    $others = challengeable_teams($conn, $t);
    if (count(team_member_ids($conn, (int)$t['team_id'])) < TEAM_MIN_MEMBERS) {
        $challengeBox = '<p class="form-hint form-hint-start">' . e(__('Your team needs at least :count players to challenge another team.', ['count' => TEAM_MIN_MEMBERS])) . '</p>';
    } elseif (!$others) {
        $challengeBox = '<p class="form-hint form-hint-start">' . e(__('No :sport team at a level close to yours yet.', ['sport' => __($t['sport'])])) . '</p>';
    } else {
        $topts = ''; foreach ($others as $o) $topts .= '<option value="' . (int)$o['team_id'] . '">' . e($o['name'] . ' · ' . __($o['district']) . ' · ' . $o['level']) . '</option>';
        $c = $conn->prepare("SELECT court_id, name FROM courts WHERE sport_type = ? AND status = 'available' AND is_published = 1 ORDER BY name");
        $c->bind_param("s", $t['sport']); $c->execute();
        $copts = ''; foreach ($c->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $copts .= '<option value="' . (int)$r['court_id'] . '">' . e($r['name']) . '</option>';
        $challengeBox = view('partials/challenge_form.html', ['action' => $self, 'csrf' => csrf_field(), 'team_id' => (int)$t['team_id'], 'teams' => raw($topts), 'courts' => raw($copts),
            'min_date' => (new DateTimeImmutable('today'))->format('Y-m-d'),
            'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d')])->html;
    }
}

$lvl = team_level_of($conn, $t);
render_page('Team', view('team.html', [
    'alerts'    => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'name'      => $t['name'],
    'sport_key' => $t['sport'],
    'facts'     => __(':sport · :district · level :level', ['sport' => __($t['sport']), 'district' => __($t['district']), 'level' => $lvl ?? '–']),
    'players'   => raw($plist),
    'invite'    => raw($inviteBox),
    'challenges'=> raw($clist),
    'challenge' => raw($challengeBox),
    'leave'     => raw($isMember && !$captain ? post_button($self, ['action' => 'leave', 'team_id' => (int)$t['team_id']], __('Leave the team'), 'btn btn-outline btn-sm', __('Leave this team?'))->html : ''),
]));
