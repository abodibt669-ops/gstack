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

$teams = input($_GET, 'view') === 'teams' && social_ready($conn);
$rows = '';
foreach ($teams ? [] : district_ranking($conn, $district, $sport) as $r) {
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
foreach ($teams ? team_ranking($conn, $district, $sport) : [] as $r) {
    $rows .= view('partials/ranking_row.html', [
        'place'    => $r['place'],
        'href'     => 'team.php?id=' . $r['team_id'],
        'name'     => $r['name'],
        'position' => __(':w won · :d drawn · :l lost', ['w' => $r['wins'], 'd' => $r['draws'], 'l' => $r['losses']]),
        'overall'  => $r['points'],
        'raters'   => __(':points points', ['points' => $r['points']]),
        'me'       => raw(''),
    ])->html;
}
if ($rows === '') $rows = '<li class="muted">' . e($teams ? __('No team here has a confirmed result yet.') : __('No one is ranked here yet.')) . '</li>';

$d = ''; foreach (array_keys(DISTRICTS) as $x) $d .= '<option value="' . e($x) . '"' . ($x === $district ? ' selected' : '') . '>' . e(__($x)) . '</option>';
$s = ''; foreach (SPORTS as $x) $s .= '<option value="' . e($x) . '"' . ($x === $sport ? ' selected' : '') . '>' . e(__($x)) . '</option>';

render_page('District ranking', view('ranking.html', [
    'title'     => __(':sport in :district', ['sport' => __($sport), 'district' => __($district)]),
    'districts' => raw($d),
    'sports'    => raw($s),
    'rows'      => raw($rows),
    'rule'      => $teams
        ? __('Teams of this district, by points from challenges both captains confirmed: :w for a win, :d for a draw.', ['w' => TEAM_POINTS['win'], 'd' => TEAM_POINTS['draw']])
        : __('Players of this district, by the overall number from the people who played with them. Only players rated by at least :count people who chose to appear.', ['count' => RATING_MIN_SHOWN]),
    'view'      => $teams ? 'teams' : 'players',
    'tabs'      => raw(social_ready($conn)
        ? '<p class="rank-tabs"><a class="btn btn-sm ' . ($teams ? 'btn-outline' : 'btn-dark') . '" href="ranking.php?' . e(http_build_query(['district' => $district, 'sport' => $sport])) . '">' . e(__('Players')) . '</a>'
          . '<a class="btn btn-sm ' . ($teams ? 'btn-dark' : 'btn-outline') . '" href="ranking.php?' . e(http_build_query(['district' => $district, 'sport' => $sport, 'view' => 'teams'])) . '">' . e(__('Teams')) . '</a></p>' : ''),
    'opt'       => (int)($card['show_in_ranking'] ?? 0) === 1 ? __('You chose to appear in your district\'s ranking.') : __('You do not appear in rankings. You can choose to on your player card.'),
]));
