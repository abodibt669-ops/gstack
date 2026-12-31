<?php
// rate.php — after a match, rate the other players in it. Only its players,
// only once it is over, and only for RATING_DAYS after.
//
// With migration 015: six skills of the match's sport (PLAYER_SKILLS), 1 to 5
// each. They make the skill numbers and the overall number on each card. A
// star average (the mean of the six) is kept too, for the lists that sort
// players by rating. Before 015: one star rating, as before.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$me  = (int)$_SESSION['user_id'];
$bid = (int)($_GET['booking'] ?? $_POST['booking'] ?? 0);
$b   = players_ready($conn) ? rateable_booking($conn, $bid, $me) : null;
if (!$b) {
    flash('error', __('This match can no longer be rated.'));
    redirect('my_bookings.php');
}
// With migration 018: players can say a teammate did not come; a player that
// two others (or the only other) say did not come cannot rate the game.
$noShows = titles_ready($conn);
if ($noShows && no_show_counted($conn, $bid, $me)) {
    flash('error', __('Players of this game said you did not come, so you cannot rate it.'));
    redirect('my_bookings.php');
}
$sport  = $b['sport_type'];
$skills = skills_ready($conn) && isset(PLAYER_SKILLS[$sport]) ? PLAYER_SKILLS[$sport] : [];

if (isPost()) {
    csrf_check();
    $star = $conn->prepare("INSERT INTO player_ratings (booking_id, rater_id, rated_id, stars) VALUES (?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE stars = VALUES(stars)");
    $n = 0; $partial = 0;
    foreach ($b['players'] as $pid) {
        if ($noShows) {
            if (!empty($_POST['noshow_' . $pid])) {
                $ns = $conn->prepare("INSERT IGNORE INTO match_no_shows (booking_id, reporter_id, player_id) VALUES (?, ?, ?)");
                $ns->bind_param("iii", $bid, $me, $pid);
                $ns->execute();
                foreach (["DELETE FROM player_skill_ratings WHERE booking_id = ? AND rater_id = ? AND rated_id = ?",
                          "DELETE FROM player_ratings WHERE booking_id = ? AND rater_id = ? AND rated_id = ?"] as $q) {
                    $d = $conn->prepare($q);
                    $d->bind_param("iii", $bid, $me, $pid);
                    $d->execute();
                }
                audit('player.no_show_said', ['booking' => $bid, 'player' => $pid]);
                continue;                                      // no ratings for someone who was not there
            }
            $un = $conn->prepare("DELETE FROM match_no_shows WHERE booking_id = ? AND reporter_id = ? AND player_id = ?");
            $un->bind_param("iii", $bid, $me, $pid);
            $un->execute();
        }
        if ($skills) {
            // All six, or none: half a rating would skew the numbers.
            $scores = [];
            foreach (array_keys($skills) as $k) {
                $v = (int)($_POST["skill_{$pid}_{$k}"] ?? 0);
                if ($v >= 1 && $v <= 5) $scores[$k] = $v;
            }
            if (!$scores) continue;
            if (count($scores) < count($skills)) { $partial++; continue; }
            $sv = $conn->prepare("INSERT INTO player_skill_ratings (booking_id, rater_id, rated_id, sport, skill, score) VALUES (?, ?, ?, ?, ?, ?)
                                  ON DUPLICATE KEY UPDATE score = VALUES(score)");
            foreach ($scores as $k => $v) {
                $sv->bind_param("iiissi", $bid, $me, $pid, $sport, $k, $v);
                $sv->execute();
            }
            $stars = (int)round(array_sum($scores) / count($scores));
        } else {
            $stars = (int)($_POST['stars_' . $pid] ?? 0);
            if ($stars < 1 || $stars > 5) continue;
        }
        $star->bind_param("iiii", $bid, $me, $pid, $stars);
        $star->execute();
        $n++;
    }
    if ($n) audit('player.rated', ['booking' => $bid, 'players' => $n, 'skills' => (bool)$skills]);
    if ($partial) {
        flash('error', __('Rate all six skills for each player you rate. :count player(s) were not saved; the rest are.', ['count' => $partial]));
        redirect('rate.php?booking=' . $bid);
    }
    flash('success', __('Thanks — your ratings are saved.'));
    redirect('my_bookings.php');
}

$rows = '';
if ($skills) {
    $given = [];
    $g = $conn->prepare("SELECT rated_id, skill, score FROM player_skill_ratings WHERE booking_id = ? AND rater_id = ?");
    $g->bind_param("ii", $bid, $me);
    $g->execute();
    foreach ($g->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $given[(int)$r['rated_id']][$r['skill']] = (int)$r['score'];
    $saidAbsent = [];
    if ($noShows) {
        $a = $conn->prepare("SELECT player_id FROM match_no_shows WHERE booking_id = ? AND reporter_id = ?");
        $a->bind_param("ii", $bid, $me);
        $a->execute();
        $saidAbsent = array_map('intval', array_column($a->get_result()->fetch_all(MYSQLI_ASSOC), 'player_id'));
    }
    foreach ($b['players'] as $i => $pid) {
        $card = player_card($conn, $pid);
        $name = $card['first_name'] ?? '';
        $lines = '';
        foreach ($skills as $k => $label) {
            $opts = '';
            for ($v = 1; $v <= 5; $v++) {
                $id = "k{$pid}_{$k}_{$v}";
                $opts .= '<input type="radio" id="' . $id . '" name="skill_' . $pid . '_' . $k . '" value="' . $v . '"'
                       . (($given[$pid][$k] ?? 0) === $v ? ' checked' : '') . '><label for="' . $id . '">' . $v . '</label>';
            }
            $lines .= '<div class="skill-line"><span class="skill-name" id="n' . $pid . '_' . $k . '">' . e(__($label)) . '</span>'
                    . '<span class="skill-scale" role="radiogroup" aria-labelledby="n' . $pid . '_' . $k . '">' . $opts . '</span></div>';
        }
        $rows .= view('partials/rate_player.html', [
            'noshow'=> raw($noShows ? '<label class="rate-noshow"><input type="checkbox" name="noshow_' . $pid . '" value="1"' . (in_array($pid, $saidAbsent, true) ? ' checked' : '') . '> '
                                      . e(__('Did not come: no ratings for this player')) . '</label>' : ''),
            'name'  => $name,
            'href'  => 'player.php?id=' . $pid,
            'lines' => raw($lines),
            'open'  => raw($i === 0 || isset($given[$pid]) ? ' open' : ''),
            'done'  => raw(isset($given[$pid]) ? '<span class="rate-done">' . e(__('Rated')) . '</span>' : ''),
        ])->html;
    }
} else {
    $given = [];
    $g = $conn->prepare("SELECT rated_id, stars FROM player_ratings WHERE booking_id = ? AND rater_id = ?");
    $g->bind_param("ii", $bid, $me);
    $g->execute();
    foreach ($g->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $given[(int)$r['rated_id']] = (int)$r['stars'];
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
}

render_page('Rate the players', view('rate.html', [
    'court' => $b['court_name'], 'date' => $b['booking_date'], 'time' => time_range($b['start_time'], $b['end_time']),
    'how'   => $skills ? __(':sport: give each player 1 to 5 on six skills. 1 is weak, 3 is good, 5 is excellent.', ['sport' => __($sport)]) : '',
    'alerts'=> take_flash(),
    'rows' => raw($rows), 'booking' => $bid, 'csrf' => csrf_field(),
]));
