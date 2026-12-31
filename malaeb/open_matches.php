<?php
// open_matches.php — group bookings whose organiser opened them to players
// at their level (includes/matches.php). Join = pay a share, like the link.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!matches_ready($conn)) redirect('courts.php');
$me = (int)$_SESSION['user_id'];
group_settle($conn);

if (isPost()) {
    csrf_check();
    $g = group_find($conn, 'group', (int)($_POST['group_id'] ?? 0));
    $why = !$g || ($g['open_level'] ?? null) === null ? __('This match is no longer open.') : open_match_refusal($conn, $g, $me);
    if ($why === '') {
        $r = group_open_share($conn, (int)$g['group_id'], $me, 'own');
        if (isset($r['share'])) {
            audit('match.joined', ['group' => (int)$g['group_id']]);
            redirect('group_pay.php?share=' . $r['share']);
        }
        $why = in_array($r['error'], ['full', 'busy'], true) ? __('The last places were just taken. Try another match.') : __('This match is no longer open.');
    }
    flash('error', $why);
    redirect('open_matches.php');
}

$sport = in_array(input($_GET, 'sport'), SPORTS, true) ? input($_GET, 'sport') : '';
$rows = '';
foreach (open_matches($conn, $sport ?: null) as $g) {
    $why = open_match_refusal($conn, $g, $me);
    [$lo, $hi] = level_range((int)$g['open_level']);
    $rows .= view('partials/open_match_row.html', [
        'sport_key' => $g['sport_type'],
        'sport'     => __($g['sport_type']),
        'court'     => $g['court_name'],
        'location'  => $g['location'],
        'when'      => ltr_isolate($g['booking_date'] . ' ' . substr($g['start_time'], 0, 5) . '–' . substr($g['end_time'], 0, 5)),
        'places'    => __(':open of :players places open', ['open' => $g['open_places'], 'players' => (int)$g['players']]),
        'level'     => __('Levels :lo to :hi', ['lo' => $lo, 'hi' => $hi]),
        'share'     => halalas_label((int)$g['share_halalas']),
        'action'    => raw($why === ''
            ? post_button('open_matches.php', ['group_id' => (int)$g['group_id']], __('Join (:amount SAR)', ['amount' => halalas_label((int)$g['share_halalas'])]), 'btn btn-primary btn-sm')->html
            : '<span class="match-why">' . e($why) . '</span>'),
    ])->html;
}
if ($rows === '') $rows = '<li class="muted">' . e(__('No open matches right now. Open your own from a group booking: book for several players, pay your share, then choose "Open to players at my level".')) . '</li>';

$opts = '<option value="">' . e(__('All sports')) . '</option>';
foreach (SPORTS as $s) $opts .= '<option value="' . e($s) . '"' . ($s === $sport ? ' selected' : '') . '>' . e(__($s)) . '</option>';

// The visitor's own level, per sport on their card, so the rule is plain.
$mine = [];
foreach (player_card($conn, $me)['sports'] ?? [] as $s) {
    $l = player_level($conn, $me, $s['sport']);
    if ($l) $mine[] = __($s['sport']) . ' ' . $l['value'] . ($l['from'] === 'card' ? ' (' . __('from your card') . ')' : '');
}

render_page('Open matches', view('open_matches.html', [
    'alerts' => take_flash(),
    'rule'   => __('Each match takes players whose level is within :band of its organiser\'s. Your level is your overall number once :count people who played with you have rated you; until then, the level on your player card (beginner 40, intermediate 60, advanced 80).',
                   ['band' => OPEN_MATCH_BAND, 'count' => RATING_MIN_SHOWN]),
    'mine'   => $mine ? __('Your level: :list', ['list' => implode(' · ', $mine)]) : __('Add your sports and level to your player card to join matches.'),
    'sports' => raw($opts),
    'rows'   => raw($rows),
]));
