<?php
// rate.php — after a match, rate the other players in it, 1 to 5 stars.
// Only its players, only once it is over, and only for RATING_DAYS after.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$me  = (int)$_SESSION['user_id'];
$bid = (int)($_GET['booking'] ?? $_POST['booking'] ?? 0);
$b   = players_ready($conn) ? rateable_booking($conn, $bid, $me) : null;
if (!$b) {
    flash('error', __('This match can no longer be rated.'));
    redirect('my_bookings.php');
}

if (isPost()) {
    csrf_check();
    $save = $conn->prepare("INSERT INTO player_ratings (booking_id, rater_id, rated_id, stars) VALUES (?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE stars = VALUES(stars)");
    $n = 0;
    foreach ($b['players'] as $pid) {
        $stars = (int)($_POST['stars_' . $pid] ?? 0);
        if ($stars < 1 || $stars > 5) continue;
        $save->bind_param("iiii", $bid, $me, $pid, $stars);
        $save->execute();
        $n++;
    }
    if ($n) audit('player.rated', ['booking' => $bid, 'players' => $n]);
    flash('success', __('Thanks — your ratings are saved.'));
    redirect('my_bookings.php');
}

$given = [];
$g = $conn->prepare("SELECT rated_id, stars FROM player_ratings WHERE booking_id = ? AND rater_id = ?");
$g->bind_param("ii", $bid, $me);
$g->execute();
foreach ($g->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $given[(int)$r['rated_id']] = (int)$r['stars'];

$rows = '';
foreach ($b['players'] as $pid) {
    $card = player_card($conn, $pid);
    $stars = '';
    for ($i = 5; $i >= 1; $i--) {
        $stars .= '<input type="radio" id="s' . $pid . '_' . $i . '" name="stars_' . $pid . '" value="' . $i . '"' . (($given[$pid] ?? 0) === $i ? ' checked' : '') . '>'
                . '<label for="s' . $pid . '_' . $i . '" title="' . $i . '">★</label>';
    }
    $rows .= '<li class="rate-row"><a href="player.php?id=' . $pid . '"><bdi>' . e($card['first_name'] ?? '') . '</bdi></a>'
           . '<span class="rate-stars" role="radiogroup" aria-label="' . e(__('Stars for :name', ['name' => $card['first_name'] ?? ''])) . '">' . $stars . '</span></li>';
}

render_page('Rate the players', view('rate.html', [
    'court' => $b['court_name'], 'date' => $b['booking_date'], 'time' => time_range($b['start_time'], $b['end_time']),
    'rows' => raw($rows), 'booking' => $bid, 'csrf' => csrf_field(),
]));
