<?php
// tournament.php — one tournament: its details, the teams in, and (for a
// logged-in player) registering a team and paying its entry fee.
require_once __DIR__ . '/bootstrap.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$t = tournaments_ready($conn) ? tournament_find($conn, $id) : null;
if (!$t) {
    http_response_code(404);
    render_page('Tournament', view('partials/message.html', ['body' => alert_error(raw(e(__('Tournament not found.')) . ' <a href="tournaments.php">' . e(__('All tournaments')) . '</a>'))]));
    return;
}
$self = 'tournament.php?id=' . $id;
$now = new DateTimeImmutable();
$left = tournament_spots_left((int)$t['max_teams'], (int)$t['paid'], (int)$t['paying']);

if (isPost()) {
    requireLogin();
    csrf_check();
    $name = input($_POST, 'team_name');
    if (!tournament_open($t, $now)) {
        flash('error', __('Registration for this tournament is closed.'));
    } elseif ($name === '' || mb_strlen($name) > 60) {
        flash('error', __('Give your team a name (up to 60 characters).'));
    } elseif ($left < 1) {
        flash('error', __('This tournament is full.'));
    } else {
        try {
            $ins = $conn->prepare("INSERT INTO tournament_teams (tournament_id, captain_id, team_name) VALUES (?, ?, ?)");
            $ins->bind_param("iis", $id, $_SESSION['user_id'], $name);
            $ins->execute();
            $tid = (int)$conn->insert_id;
            audit('tournament.team_registered', ['tournament' => $id, 'team' => $tid]);
            redirect('tournament_pay.php?team=' . $tid);
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;
            flash('error', __('A team with that name is already in. Choose another name.'));
        }
    }
    redirect($self);
}

if (!isLoggedIn()) remember_return_to($self);   // log in, then back here

$teams = '';
foreach (tournament_teams($conn, $id) as $tm) $teams .= '<li><bdi>' . e($tm['team_name']) . '</bdi></li>';

$action = '';
if ($t['status'] !== 'open') {
    $action = alert_error(__('This tournament was cancelled.'))->html;
} elseif (!isLoggedIn()) {
    $action = '<p>' . e(__('Log in to register your team.')) . '</p><a class="btn btn-primary" href="login.php">' . e(__('Log in')) . '</a>';
} elseif (!tournament_open($t, $now)) {
    $action = '<p class="muted">' . e(__('Registration for this tournament is closed.')) . '</p>';
} else {
    $mine = $conn->prepare("SELECT team_id, team_name, status, created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS fresh
                            FROM tournament_teams WHERE tournament_id = ? AND captain_id = ? AND status IN ('pending', 'paid') ORDER BY team_id DESC LIMIT 1");
    $mine->bind_param("ii", $id, $_SESSION['user_id']);
    $mine->execute();
    $m = $mine->get_result()->fetch_assoc();
    if ($m && $m['status'] === 'paid') {
        $action = '<p class="group-paid">✓ ' . e(__('Your team :name is in.', ['name' => $m['team_name']])) . '</p>';
    } elseif ($m && (int)$m['fresh'] === 1) {
        $action = '<a class="btn btn-primary" href="tournament_pay.php?team=' . (int)$m['team_id'] . '">' . e(__('Pay the entry fee for :name', ['name' => $m['team_name']])) . '</a>';
    } elseif ($left < 1) {
        $action = '<p class="muted">' . e(__('This tournament is full.')) . '</p>';
    } else {
        $action = view('partials/team_form.html', ['id' => $id, 'csrf' => csrf_field(), 'fee' => halalas_label((int)$t['fee_halalas'])])->html;
    }
}

render_page('Tournament', view('tournament.html', [
    'alerts' => take_flash(),
    'policy' => checkout_policy_html(0, null, 'tournament'),
    'name' => $t['name'], 'sport' => __($t['sport_type']), 'court' => $t['court_name'], 'location' => $t['location'],
    'date' => $t['play_date'], 'time' => time_range($t['start_time'], $t['end_time']),
    'size' => __(':count a side', ['count' => (int)$t['team_size']]), 'fee' => halalas_label((int)$t['fee_halalas']),
    'register_by' => ltr_isolate(substr($t['register_by'], 0, 16)),
    'paid' => (int)$t['paid'], 'max' => (int)$t['max_teams'],
    'teams' => raw($teams ?: '<li class="muted">' . e(__('No teams yet')) . '</li>'),
    'action' => raw($action),
]));
