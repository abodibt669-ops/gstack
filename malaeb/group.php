<?php
// group.php — one group booking, as everyone with the link sees it
// (group.php?t=<token>). Friends pay their share here; the organiser finds
// the link to send and can pay for the places still open. See includes/groups.php.
require_once __DIR__ . '/bootstrap.php';

$token = input($_GET, 't') ?: input($_POST, 't');
$g = null;
if (groups_ready($conn) && group_token_ok($token)) {
    group_settle($conn);
    $g = group_find($conn, 'token', $token);
}
if (!$g) {
    http_response_code(404);
    render_page('Group booking', view('partials/message.html', [
        'body' => alert_error(raw(e(__('This group booking link is not valid.')) . ' <a href="courts.php">' . e(__('Back to courts')) . '</a>')),
    ]));
    return;
}
$self = 'group.php?t=' . $g['token'];

if (isPost()) {
    requireLogin();
    csrf_check();
    // The organiser opens the match to players at their level, or closes it.
    if (in_array(input($_POST, 'action'), ['open_match', 'close_match'], true) && matches_ready($conn)) {
        $why = open_match_set($conn, $g, (int)$_SESSION['user_id'], input($_POST, 'action') === 'open_match');
        $why === ''
            ? flash('success', input($_POST, 'action') === 'open_match'
                ? __('Your match is open: players at your level can find it in Open matches and take a place.')
                : __('Your match is no longer open to other players. The link still works for your friends.'))
            : flash('error', $why);
        redirect($self);
    }
    $kind = input($_POST, 'action') === 'rest' ? 'rest' : 'own';
    $r = group_open_share($conn, (int)$g['group_id'], (int)$_SESSION['user_id'], $kind);
    if (isset($r['share'])) redirect('group_pay.php?share=' . $r['share']);
    flash('error', match ($r['error']) {
        'already'   => __('Your share is already paid.'),
        'full'      => __('Every place in this group is paid for.'),
        'busy'      => __('The last places are being paid for right now. Try again in a few minutes.'),
        'late'      => __('The time to pay for this group has passed.'),
        'confirmed' => __('This group booking is already confirmed.'),
        default     => __('This group booking can no longer be paid.'),
    });
    redirect($self);
}

if (!isLoggedIn()) remember_return_to($self);   // log in or sign up, then back here

$now        = new DateTimeImmutable();
$stage      = group_stage($g, $now);
$me         = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
$organizer  = $me === (int)$g['organizer_id'];
$counts     = group_counts($conn, (int)$g['group_id']);
$players    = (int)$g['players'];
$open       = max(0, $players - $counts['paid'] - $counts['paying']);
$mine       = $me ? group_user_share($conn, (int)$g['group_id'], $me) : null;
$share      = halalas_label((int)$g['share_halalas']);
$link       = payment_url_to('group.php', ['t' => $g['token']]);
$firstName  = fn(string $n) => explode(' ', trim($n))[0];
$when       = fn(string $dt) => ltr_isolate(substr($dt, 0, 16));

$payers = '';
foreach (group_payers($conn, (int)$g['group_id']) as $p) {
    $payers .= '<li>' . e($firstName($p['full_name']))
             . ((int)$p['covers'] > 1 ? ' <span class="muted">(' . e(__(':count places', ['count' => (int)$p['covers']])) . ')</span>' : '')
             . ((int)$p['user_id'] === (int)$g['organizer_id'] ? ' <span class="muted">· ' . e(__('organiser')) . '</span>' : '')
             . '</li>';
}

// What this visitor can do now.
$actions = '';
$note    = '';
switch ($stage) {
    case 'confirmed':
        $note = alert_success(__('Everyone has paid. This booking is confirmed.'))->html;
        break;
    case 'cancelled':
        $note = alert_error(__('This group booking was cancelled.'))->html;
        break;
    case 'unpaid':
        $note = '<p class="muted">' . e(__('The organiser has not paid their share yet. The link works once they have.')) . '</p>';
        if ($organizer && $mine && $mine['status'] === 'pending' && (int)$mine['fresh'] === 1) {
            $actions .= '<a class="btn btn-primary" href="group_pay.php?share=' . (int)$mine['share_id'] . '">'
                      . e(__('Pay my share (:amount SAR)', ['amount' => halalas_label((int)$mine['amount_halalas'])])) . '</a>';
        }
        break;
    default:   // collecting, organizer
        $note = $stage === 'collecting'
            ? '<p class="group-deadline">' . e(__('Friends can pay until')) . ' <strong>' . e($when($g['pay_by'])) . '</strong></p>'
            : '<p class="group-deadline">' . e(__('The time for friends to pay has passed. If the open places are not paid for by')) . ' <strong>' . e($when($g['hold_until'])) . '</strong>'
              . e(__(', the booking is cancelled.')) . '</p>';
        if (!$me) {
            $actions .= '<p>' . e(__('Log in or create an account to pay your share.')) . '</p>'
                      . '<div class="form-actions"><a class="btn btn-primary" href="login.php">' . e(__('Log in')) . '</a>'
                      . '<a class="btn btn-dark" href="register.php">' . e(__('Create an account')) . '</a></div>';
        } elseif ($organizer) {
            if ($open > 0 && $stage === 'collecting' && requests_ready($conn)) {
                $actions .= '<a class="btn btn-primary" href="need_player.php?t=' . e($g['token']) . '">' . e(__('Short of a player? Find one nearby')) . '</a>';
            }
            // Or let any player at the organiser's level take the open places.
            if ($open > 0 && $stage === 'collecting' && matches_ready($conn)) {
                if (($g['open_level'] ?? null) === null) {
                    $actions .= post_button($self, ['t' => $g['token'], 'action' => 'open_match'], __('Open to players at my level'), 'btn btn-dark')->html;
                } else {
                    [$lo, $hi] = level_range((int)$g['open_level']);
                    $actions .= '<p class="group-open">' . e(__('Open match: players at levels :lo to :hi can take a place.', ['lo' => $lo, 'hi' => $hi])) . '</p>'
                              . post_button($self, ['t' => $g['token'], 'action' => 'close_match'], __('Close to other players'), 'btn btn-outline btn-sm')->html;
                }
            }
            if ($open > 0 && ($stage === 'collecting' || $g['unpaid_policy'] === 'organizer')) {
                $actions .= post_button($self, ['t' => $g['token'], 'action' => 'rest'],
                    __('Pay for the :count open places (:amount SAR)', ['count' => $open, 'amount' => halalas_label($open * (int)$g['share_halalas'])]),
                    $stage === 'organizer' ? 'btn btn-primary' : 'btn btn-dark btn-sm')->html;
            }
        } elseif ($mine && $mine['status'] === 'paid') {
            $actions .= '<p class="group-paid">✓ ' . e(__('Your share is paid.')) . '</p>';
        } elseif ($stage === 'collecting' && $open > 0) {
            $actions .= post_button($self, ['t' => $g['token'], 'action' => 'own'],
                __('Pay my share (:amount SAR)', ['amount' => $share]), 'btn btn-primary')->html;
        } elseif ($stage === 'collecting') {
            $actions .= '<p class="muted">' . e($counts['paying'] > 0
                ? __('The last places are being paid for right now. Try again in a few minutes.')
                : __('Every place in this group is paid for.')) . '</p>';
        }
}

// The link to send, for the organiser and anyone who has paid, while friends can still join.
$shareBox = '';
if ($stage === 'collecting' && ($organizer || ($mine && $mine['status'] === 'paid'))) {
    $msg = __('Join my game at :court on :date, :time. Pay your share (:amount SAR) here:', [
        'court' => $g['court_name'], 'date' => $g['booking_date'],
        'time' => substr($g['start_time'], 0, 5) . '-' . substr($g['end_time'], 0, 5), 'amount' => $share]);
    $shareBox = view('partials/group_share_box.html', [
        'link'     => $link,
        'whatsapp' => 'https://wa.me/?text=' . rawurlencode($msg . ' ' . $link),
    ])->html;
}

render_page('Group booking', view('group.html', [
    'alerts'    => take_flash(),
    'policy'    => checkout_policy_html(0, new DateTimeImmutable($g['booking_date'] . ' ' . $g['start_time']), 'group'),
    'sport'     => __($g['sport_type']),
    'court'     => $g['court_name'],
    'location'  => $g['location'],
    'date'      => $g['booking_date'],
    'time'      => time_range($g['start_time'], $g['end_time']),
    'organizer' => $firstName($g['organizer_name']),
    'players'   => $players,
    'share'     => $share,
    'total'     => number_format((float)$g['total_price'], 2),
    'paid'      => min($players, $counts['paid']),
    'payers'    => raw($payers ?: '<li class="muted">' . e(__('No one yet')) . '</li>'),
    'note'      => raw($note),
    'actions'   => raw($actions),
    'share_box' => raw($shareBox),
]));
