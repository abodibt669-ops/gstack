<?php
// nearby.php — players near you at your level, in a sport (includes/social.php).
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!social_ready($conn)) redirect('player.php');
$me = (int)$_SESSION['user_id'];
$card = player_card($conn, $me);
$sport = in_array(input($_GET, 'sport'), SPORTS, true) ? input($_GET, 'sport') : ($card['main_sport'] ?? 'Football');
$mine = player_level($conn, $me, $sport);
$games = array_values(array_filter(my_open_games($conn, $me), fn($g) => $g['sport_type'] === $sport));

$rows = '';
foreach (players_near($conn, $me, $sport) as $p) {
    $opts = '';
    foreach ($games as $g) $opts .= '<option value="' . (int)$g['group_id'] . '">' . e($g['booking_date'] . ' ' . substr($g['start_time'], 0, 5)) . '</option>';
    $rows .= view('partials/nearby_row.html', [
        'href'     => 'player.php?id=' . $p['user_id'],
        'name'     => $p['first_name'],
        'facts'    => __($p['district']) . ($p['position'] ? ' · ' . position_label($sport, $p['position']) : ''),
        'level'    => $p['level']['value'] . ($p['level']['from'] === 'card' ? ' ' . __('(new)') : ''),
        'invite'   => raw($games ? view('partials/invite_game_form.html', ['csrf' => csrf_field(), 'user_id' => $p['user_id'], 'options' => raw($opts), 'back' => 'nearby'])->html : ''),
    ])->html;
}
$empty = !$card || !$card['district'] ? __('Set your district on your player card to find players near you.')
       : (!$mine ? __('Add :sport to your player card with your level to find players at your level.', ['sport' => __($sport)])
       : __('No one near you at your level in :sport right now.', ['sport' => __($sport)]));
if ($rows === '') $rows = '<li class="muted">' . e($empty) . '</li>';
$opts = ''; foreach (SPORTS as $s) $opts .= '<option value="' . e($s) . '"' . ($s === $sport ? ' selected' : '') . '>' . e(__($s)) . '</option>';

render_page('Players near you', view('nearby.html', [
    'sports' => raw($opts),
    'rows'   => raw($rows),
    'rule'   => $mine ? __('Your level in :sport is :level. Listed: players within :km km who take invites, at levels :lo to :hi.', [
                    'sport' => __($sport), 'level' => $mine['value'], 'km' => NEARBY_KM,
                    'lo' => level_range($mine['value'])[0], 'hi' => level_range($mine['value'])[1]]) : '',
    'games'  => $games ? '' : __('Book a court for several players to invite someone to your game.'),
]));
