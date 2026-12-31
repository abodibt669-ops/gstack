<?php
// ranking.php — a district's best players in one sport, by the overall
// number from other players' ratings. Only players with enough ratings who
// chose to appear (on their card). See includes/matches.php.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!matches_ready($conn)) redirect('courts.php');
$me = (int)$_SESSION['user_id'];
$card = player_card($conn, $me);

$district = array_key_exists(input($_GET, 'district'), DISTRICTS) ? input($_GET, 'district') : ($card['district'] ?? array_key_first(DISTRICTS));
$sport    = in_array(input($_GET, 'sport'), SPORTS, true) ? input($_GET, 'sport') : ($card['main_sport'] ?? 'Football');

$rows = '';
foreach (district_ranking($conn, $district, $sport) as $r) {
    $rows .= view('partials/ranking_row.html', [
        'place'    => $r['place'],
        'href'     => 'player.php?id=' . $r['user_id'],
        'name'     => $r['first_name'],
        'position' => $r['position'] ? position_label($sport, $r['position']) : '',
        'overall'  => $r['overall'],
        'raters'   => __(':count ratings', ['count' => $r['raters']]),
        'me'       => raw($r['user_id'] === $me ? ' is-me' : ''),
    ])->html;
}
if ($rows === '') $rows = '<li class="muted">' . e(__('No one is ranked here yet.')) . '</li>';

$d = ''; foreach (array_keys(DISTRICTS) as $x) $d .= '<option value="' . e($x) . '"' . ($x === $district ? ' selected' : '') . '>' . e(__($x)) . '</option>';
$s = ''; foreach (SPORTS as $x) $s .= '<option value="' . e($x) . '"' . ($x === $sport ? ' selected' : '') . '>' . e(__($x)) . '</option>';

render_page('District ranking', view('ranking.html', [
    'title'     => __(':sport in :district', ['sport' => __($sport), 'district' => __($district)]),
    'districts' => raw($d),
    'sports'    => raw($s),
    'rows'      => raw($rows),
    'rule'      => __('Players of this district, by the overall number from the people who played with them. Only players rated by at least :count people who chose to appear.', ['count' => RATING_MIN_SHOWN]),
    'opt'       => (int)($card['show_in_ranking'] ?? 0) === 1 ? __('You chose to appear in your district\'s ranking.') : __('You do not appear in rankings. You can choose to on your player card.'),
]));
