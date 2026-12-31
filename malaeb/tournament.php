<?php
// tournament.php — one tournament: its details, the teams in, and (for a
// logged-in player) registering a team and paying its entry fee.
require_once __DIR__ . '/bootstrap.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if (leagues_ready($conn)) { league_schedule_due($conn); results_expire($conn); }
$t = tournaments_ready($conn) ? tournament_find($conn, $id) : null;
if (!$t) {
    http_response_code(404);
    render_page('Tournament', view('partials/message.html', ['body' => alert_error(raw(e(__('Tournament not found.')) . ' <a href="tournaments.php">' . e(__('All tournaments')) . '</a>'))]));
    return;
}
$self = 'tournament.php?id=' . $id;
$now = new DateTimeImmutable();
$left = tournament_spots_left((int)$t['max_teams'], (int)$t['paid'], (int)$t['paying']);
$monthly = ($t['kind'] ?? 'day') === 'monthly' && leagues_ready($conn);

// A monthly district tournament: enter one of your teams, give scores.
if ($monthly && isPost()) {
    requireLogin();
    csrf_check();
    $me = (int)$_SESSION['user_id'];
    if (input($_POST, 'action') === 'score') {
        $mt = league_match_find($conn, (int)($_POST['match_id'] ?? 0));
        $why = $mt && (int)$mt['tournament_id'] === $id ? league_report($conn, $mt, $me, valid_score(input($_POST, 'home')), valid_score(input($_POST, 'away'))) : __('Something went wrong. Please try again.');
        $why === '' ? flash('success', __('Thanks. The score counts once both captains give the same one.')) : flash('error', $why);
        redirect($self . '#matches');
    }
    $sq = null;
    foreach (league_eligible_squads($conn, $t, $me) as $x) if ((int)$x['team_id'] === (int)($_POST['squad_id'] ?? 0)) $sq = $x;
    if (!tournament_open($t, $now)) {
        flash('error', __('Registration for this tournament is closed.'));
    } elseif (!$sq) {
        flash('error', __('Choose one of your teams.'));
    } elseif ($left < 1) {
        flash('error', __('This tournament is full.'));
    } else {
        try {
            $ins = $conn->prepare("INSERT INTO tournament_teams (tournament_id, captain_id, squad_id, team_name) VALUES (?, ?, ?, ?)");
            $ins->bind_param("iiis", $id, $me, $sq['team_id'], $sq['name']);
            $ins->execute();
            $tid = (int)$conn->insert_id;
            audit('tournament.team_registered', ['tournament' => $id, 'team' => $tid, 'squad' => (int)$sq['team_id']]);
            redirect('tournament_pay.php?team=' . $tid);
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;
            flash('error', __('A team with that name is already in. Choose another name.'));
        }
    }
    redirect($self);
}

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
    } elseif ($monthly) {
        $opts = '';
        foreach (league_eligible_squads($conn, $t, (int)$_SESSION['user_id']) as $sq) $opts .= '<option value="' . (int)$sq['team_id'] . '">' . e($sq['name']) . '</option>';
        $action = $opts !== ''
            ? view('partials/league_entry_form.html', ['id' => $id, 'csrf' => csrf_field(), 'options' => raw($opts), 'fee' => halalas_label((int)$t['fee_halalas'])])->html
            : '<p class="muted">' . e(__('To enter, captain a :sport team of :district with at least :count players.', ['sport' => __($t['sport_type']), 'district' => __($t['district']), 'count' => TEAM_MIN_MEMBERS]))
              . '</p><a class="btn btn-outline btn-sm" href="teams.php">' . e(__('My teams')) . '</a>';
    } else {
        $action = view('partials/team_form.html', ['id' => $id, 'csrf' => csrf_field(), 'fee' => halalas_label((int)$t['fee_halalas'])])->html;
    }
}

// ---- a monthly tournament: nights, schedule, table ---------------------------------
$league = '';
if ($monthly) {
    $nights = array_column(league_nights($conn, $id), 'play_date');
    $days = array_unique(array_map(fn($d) => __(weekday_names()[(int)(new DateTimeImmutable($d))->format('w')]), $nights));
    $matches = league_matches($conn, $id);
    $me = isLoggedIn() ? (int)$_SESSION['user_id'] : 0;
    $rowsM = '';
    foreach ($matches as $mt) {
        $over = match_over($mt);
        $side = (int)$mt['home_captain'] === $me ? 'home' : ((int)$mt['away_captain'] === $me ? 'away' : null);
        $form = $side && $over && $mt['status'] === 'scheduled'
            ? score_form($self, ['id' => $id, 'action' => 'score', 'match_id' => (int)$mt['match_id']], $mt, $side, $mt['home_name'], $mt['away_name']) : '';
        $rowsM .= view('partials/league_match_row.html', [
            'mine'  => $side ? 'is-mine' : '',
            'when'  => raw(ltr_isolate($mt['play_date'] . ' ' . substr($mt['start_time'], 0, 5))),
            'home'  => $mt['home_name'], 'away' => $mt['away_name'],
            'score' => $mt['status'] === 'played' ? $mt['home_score'] . ' – ' . $mt['away_score'] : __('v'),
            'state' => $mt['status'] === 'played' ? '' : result_line($mt, $over),   // a played match shows its score in the row
            'form'  => raw($form),
        ])->html;
    }
    $table = '';
    $champs = league_champions($conn, $t);
    foreach ($matches ? league_table($conn, $t) : [] as $r) {
        $table .= '<tr' . (in_array($r['id'], $champs, true) ? ' class="is-champion"' : '') . '><td>' . $r['place'] . '</td><td class="cell-title"><bdi>' . e($r['name']) . '</bdi>'
                . (in_array($r['id'], $champs, true) ? ' <span class="champion-tag">' . e(__('Champion')) . '</span>' : '') . '</td>'
                . '<td>' . $r['played'] . '</td><td>' . $r['w'] . '</td><td>' . $r['d'] . '</td><td>' . $r['l'] . '</td><td><bdi dir="ltr">' . ($r['for'] - $r['against']) . '</bdi></td><td><strong>' . $r['points'] . '</strong></td></tr>';
    }
    $league = view('partials/league_block.html', [
        'facts'    => raw(str_replace('{TIME}', '<span class="nw">' . e(time_range($t['start_time'], $t['end_time'])) . '</span>',
                          e(__(':district · :month · :days, :time · :minutes minutes a match', ['district' => __($t['district']), 'month' => month_label((string)$t['league_month']),
                                'days' => implode(__(', '), $days), 'time' => '{TIME}', 'minutes' => (int)$t['match_minutes']])))),
        'schedule' => $matches ? '' : ($t['status'] === 'open' ? __('The schedule is made when registration closes: every team plays every other team once, and each captain gets their first match by text.') : ''),
        'has'      => $matches ? '' : 'hidden',
        'table'    => raw($table),
        'matches'  => raw($rowsM),
        'rule'     => __('After each match both captains give the score. It counts only when both give the same one: :w points a win, :d a draw. Different scores count for no one until they agree, and if they do not agree within :days days the match counts for no one.',
                        ['w' => TEAM_POINTS['win'], 'd' => TEAM_POINTS['draw'], 'days' => RESULT_AGREE_DAYS]),
    ])->html;
}

render_page('Tournament', view('tournament.html', [
    'alerts' => take_flash(),
    'policy' => checkout_policy_html(0, null, 'tournament'),
    'name' => $t['name'], 'sport' => __($t['sport_type']), 'court' => $t['court_name'], 'location' => $t['location'],
    'date' => $monthly ? month_label((string)$t['league_month']) : $t['play_date'], 'time' => time_range($t['start_time'], $t['end_time']),
    'kind' => $monthly ? __('Monthly district tournament') : __('Tournament'),
    'league' => raw($league),
    'size' => __(':count a side', ['count' => (int)$t['team_size']]), 'fee' => halalas_label((int)$t['fee_halalas']),
    'register_by' => ltr_isolate(substr($t['register_by'], 0, 16)),
    'paid' => (int)$t['paid'], 'max' => (int)$t['max_teams'],
    'teams' => raw($teams ?: '<li class="muted">' . e(__('No teams yet')) . '</li>'),
    'action' => raw($action),
]));
