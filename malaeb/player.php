<?php
// player.php — a player card. player.php is your own (and edits it);
// player.php?id=N is someone else's, as other players see it
// (the list of what shows is at the top of includes/players.php).
require_once __DIR__ . '/bootstrap.php';
requireLogin();

if (!players_ready($conn)) redirect('my_bookings.php');
$me = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? $me);
points_award_matches($conn);

if (isPost() && $id === $me) {
    csrf_check();
    $district = input($_POST, 'district');
    $district = array_key_exists($district, DISTRICTS) ? $district : null;
    $open = !empty($_POST['open_to_invites']) ? 1 : 0;
    $conn->begin_transaction();
    try {
        $p = $conn->prepare("INSERT INTO player_profiles (user_id, district, open_to_invites) VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE district = VALUES(district), open_to_invites = VALUES(open_to_invites)");
        $p->bind_param("isi", $me, $district, $open);
        $p->execute();
        $d = $conn->prepare("DELETE FROM player_sports WHERE user_id = ?");
        $d->bind_param("i", $me);
        $d->execute();
        // Only the sports the player picked. A sport just picked (before its
        // position was chosen, or with scripts off) starts at its first
        // position and the middle level, to be set after.
        $ins = $conn->prepare("INSERT INTO player_sports (user_id, sport, position, level) VALUES (?, ?, ?, ?)");
        foreach (player_picked_sports($_POST) as $sport) {
            $pos = input($_POST, 'pos_' . $sport);
            $lvl = input($_POST, 'lvl_' . $sport);
            if (!isset(PLAYER_POSITIONS[$sport][$pos])) $pos = array_key_first(PLAYER_POSITIONS[$sport]);
            if (!isset(PLAYER_LEVELS[$lvl])) $lvl = 'intermediate';
            $ins->bind_param("isss", $me, $sport, $pos, $lvl);
            $ins->execute();
        }
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    audit('player.card_saved', ['district' => $district, 'open' => $open]);
    flash('success', __('Your player card is saved.'));
    redirect('player.php');
}

$card = player_card($conn, $id);
if (!$card) {
    http_response_code(404);
    render_page('Player card', view('partials/message.html', ['body' => alert_error(__('There is no player card here.'))]));
    return;
}

$sports = '';
foreach ($card['sports'] as $s) {
    $sports .= '<li data-sport="' . e($s['sport']) . '"><strong>' . e(__($s['sport'])) . '</strong> · '
             . e(position_label($s['sport'], $s['position'])) . ' · <span class="muted">' . e(__(PLAYER_LEVELS[$s['level']])) . '</span></li>';
}
$view = view('partials/player_card.html', [
    'name'     => $card['first_name'],
    'initial'  => mb_substr($card['first_name'], 0, 1),
    'district' => $card['district'] ? __($card['district']) : __('District not set'),
    'sports'   => raw($sports ?: '<li class="muted">' . e(__('No sports on this card yet.')) . '</li>'),
    'rating'   => raw($card['rating'] !== null
        ? '<span class="stars" aria-hidden="true">' . stars_text($card['rating']) . '</span> <strong>' . e(number_format($card['rating'], 1)) . '</strong> <span class="muted">(' . e(__(':count ratings', ['count' => $card['raters']])) . ')</span>'
        : '<span class="muted">' . e(__('Not enough ratings yet')) . '</span>'),
    'matches'  => $card['matches'],
    'points'   => $card['points'],
    'open'     => $card['open_to_invites'] ? __('Open to invites') : __('Not taking invites'),
]);

$form = '';
if ($id === $me) {
    // The player picks their sports; only those get position and level
    // fields. The other sports' fields are there but hidden, and js/main.js
    // shows them the moment a sport is picked.
    $mine = array_column($card['sports'], null, 'sport');
    $rows = ''; $picks = '';
    foreach (SPORTS as $sport) {
        $on = isset($mine[$sport]);
        $picks .= '<label class="sport-pick"><input type="checkbox" name="sports[]" value="' . e($sport) . '" data-sport-pick="' . e($sport) . '"'
                . ($on ? ' checked' : '') . '> ' . e(__($sport)) . '</label>';
        $pos = '';
        foreach (PLAYER_POSITIONS[$sport] as $k => $label) {
            $pos .= '<option value="' . $k . '"' . (($mine[$sport]['position'] ?? '') === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
        }
        $lvl = '';
        foreach (PLAYER_LEVELS as $k => $label) {
            $lvl .= '<option value="' . $k . '"' . (($mine[$sport]['level'] ?? 'intermediate') === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
        }
        $rows .= view('partials/player_sport_row.html', ['sport' => $sport, 'sport_label' => __($sport), 'positions' => raw($pos), 'levels' => raw($lvl),
                                                         'hidden' => raw($on ? '' : ' hidden')])->html;
    }
    $districts = '<option value="">' . e(__('Choose your district')) . '</option>';
    foreach (array_keys(DISTRICTS) as $d) {
        $districts .= '<option value="' . e($d) . '"' . ($card['district'] === $d ? ' selected' : '') . '>' . e(__($d)) . '</option>';
    }
    $form = view('partials/player_form.html', [
        'csrf' => csrf_field(), 'rows' => raw($rows), 'picks' => raw($picks), 'districts' => raw($districts),
        'open_checked' => raw($card['open_to_invites'] ? ' checked' : ''),
        'points_note' => __('Your :points points are worth :sar SAR off your own share of a group booking (up to :percent% of it).', [
            'points' => $card['points'], 'sar' => halalas_label($card['points'] * POINT_VALUE_HALALAS), 'percent' => POINTS_MAX_SHARE_PERCENT]),
    ])->html;
}

render_page($id === $me ? 'My player card' : 'Player card', view('player.html', [
    'alerts' => take_flash(),
    'title'  => $id === $me ? __('My player card') : __('Player card'),
    'card'   => $view,
    'form'   => raw($form),
    'others' => $id === $me ? __('Other players see your first name, district, sports, positions and levels, whether you take invites, your rating once :count people have rated you, your matches and your points. Never your surname, phone or email.', ['count' => RATING_MIN_SHOWN]) : '',
]));
