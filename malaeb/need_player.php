<?php
// need_player.php — «ناقصنا لاعب». For the organiser of a group booking with
// a place still open: say which position is missing, see free players
// nearby who play it, invite one. Also where an invited player says
// "no thanks". See includes/requests.php.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$me = (int)$_SESSION['user_id'];
if (!requests_ready($conn)) redirect('my_bookings.php');

if (isPost() && input($_POST, 'action') === 'decline') {
    csrf_check();
    $iid = (int)($_POST['invite_id'] ?? 0);
    $d = $conn->prepare("UPDATE player_invites SET status = 'declined' WHERE invite_id = ? AND user_id = ? AND status = 'sent'");
    $d->bind_param("ii", $iid, $me);
    $d->execute();
    if ($d->affected_rows) audit('invite.declined', ['invite' => $iid]);
    flash('success', __('Invite declined.'));
    redirect('my_bookings.php');
}

$token = input($_GET, 't') ?: input($_POST, 't');
$g = group_token_ok($token) ? group_find($conn, 'token', $token) : null;
$stage = $g ? group_stage($g, new DateTimeImmutable()) : '';
if (!$g || (int)$g['organizer_id'] !== $me || $stage !== 'collecting') {
    flash('error', __('Only the organiser of a group booking that is still collecting can look for a player.'));
    redirect($g ? 'group.php?t=' . $g['token'] : 'my_bookings.php');
}
$self = 'need_player.php?t=' . $g['token'];
$counts = group_counts($conn, (int)$g['group_id']);
$open = (int)$g['players'] - $counts['paid'] - $counts['paying'];
$positions = PLAYER_POSITIONS[$g['sport_type']];
$req = request_open($conn, (int)$g['group_id']);

if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');
    if ($action === 'position') {
        $pos = input($_POST, 'position');
        if (!isset($positions[$pos])) { flash('error', __('Choose a position from the list.')); redirect($self); }
        if ($req) {
            $u = $conn->prepare("UPDATE team_requests SET position = ? WHERE request_id = ?");
            $u->bind_param("si", $pos, $req['request_id']);
            $u->execute();
        } else {
            $i = $conn->prepare("INSERT INTO team_requests (group_id, position) VALUES (?, ?)");
            $i->bind_param("is", $g['group_id'], $pos);
            $i->execute();
        }
        audit('request.posted', ['group' => (int)$g['group_id'], 'position' => $pos]);
        redirect($self);
    }
    if ($action === 'invite' && $req) {
        $uid = (int)($_POST['user_id'] ?? 0);
        $sent = count(array_filter(request_invited($conn, (int)$req['request_id']), fn($s) => $s === 'sent'));
        $ok = array_filter(request_candidates($conn, $g, $req['position']), fn($p) => (int)$p['user_id'] === $uid);
        if ($open < 1) {
            flash('error', __('Every place in this group is paid for.'));
        } elseif ($sent >= INVITES_PER_REQUEST) {
            flash('error', __('You can have :count invites out at once. Wait for an answer first.', ['count' => INVITES_PER_REQUEST]));
        } elseif (!$ok) {
            flash('error', __('That player is no longer free for this game.'));
        } else {
            $p = array_values($ok)[0];
            $ins = $conn->prepare("INSERT IGNORE INTO player_invites (request_id, user_id) VALUES (?, ?)");
            $ins->bind_param("ii", $req['request_id'], $uid);
            $ins->execute();
            if ($ins->affected_rows) {
                $vars = ['who' => explode(' ', trim($g['organizer_name']))[0], 'position' => '', 'court' => $g['court_name'],
                         'when' => $g['booking_date'] . ' ' . substr($g['start_time'], 0, 5)];
                $pos = $req['position']; $sport = $g['sport_type'];
                sms_notify((string)$p['phone'], in_both_langs(fn() => __('Wagti: :who\'s team needs a :position at :court, :when. Open Wagti to join and pay your share.',
                    array_merge($vars, ['position' => position_label($sport, $pos)]))));
                audit('request.invited', ['request' => (int)$req['request_id'], 'player' => $uid]);
            }
            flash('success', __('Invite sent. :name gets a text and a note on the site; the first to pay takes the place.', ['name' => explode(' ', trim($p['full_name']))[0]]));
        }
        redirect($self);
    }
    redirect($self);
}

$opts = '';
foreach ($positions as $k => $label) {
    $opts .= '<option value="' . $k . '"' . (($req['position'] ?? '') === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
}
$list = '';
if ($req) {
    $invited = request_invited($conn, (int)$req['request_id']);
    foreach (request_candidates($conn, $g, $req['position']) as $p) {
        $status = $invited[(int)$p['user_id']] ?? null;
        $list .= view('partials/candidate_row.html', [
            'id'       => (int)$p['user_id'],
            'name'     => explode(' ', trim($p['full_name']))[0],
            'level'    => __(PLAYER_LEVELS[$p['level']]),
            'district' => $p['district'] ? __($p['district']) : '',
            'km'       => $p['km'] !== null ? __(':km km away', ['km' => $p['km']]) : '',
            'rating'   => $p['rating'] !== null ? '★ ' . number_format($p['rating'], 1) : __('New'),
            'action'   => raw($status === 'sent' ? '<span class="status-pending">' . e(__('Invited')) . '</span>'
                : ($status === 'declined' ? '<span class="status-cancelled">' . e(__('Declined')) . '</span>'
                : post_button($self, ['action' => 'invite', 't' => $g['token'], 'user_id' => (int)$p['user_id']], __('Invite'), 'btn btn-primary btn-sm')->html)),
        ])->html;
    }
    if ($list === '') $list = '<li class="muted">' . e(__('No free players nearby play this position at that time yet. Try another position, or share the group link.')) . '</li>';
}

render_page('Short of a player', view('need_player.html', [
    'alerts'  => take_flash(),
    'court'   => $g['court_name'],
    'sport'   => __($g['sport_type']),
    'date'    => $g['booking_date'],
    'time'    => time_range($g['start_time'], $g['end_time']),
    'open'    => $open,
    'share'   => halalas_label((int)$g['share_halalas']),
    'token'   => $g['token'],
    'options' => raw($opts),
    'list'    => raw($req ? '<h2 class="section-title section-title-sm">' . e(__('Free players nearby: :position', ['position' => position_label($g['sport_type'], $req['position'])])) . '</h2>'
                         . '<p class="muted">' . e(__('Within :km km of the court, free at that time, and open to invites.', ['km' => NEARBY_KM])) . '</p><ul class="candidates">' . $list . '</ul>' : ''),
    'csrf'    => csrf_field(),
]));
