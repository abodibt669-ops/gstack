<?php
// owner/tournaments.php — an owner's tournaments: open one on a court you
// own, see the teams, cancel. See includes/tournaments.php.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

if (!tournaments_ready($conn)) redirect('dashboard.php');
$me = (int)$_SESSION['user_id'];
$isAdmin = isAdmin();
$error = '';
$f = ['court' => '', 'name' => '', 'date' => '', 'start' => '', 'end' => '', 'size' => '5', 'teams' => '8', 'fee' => '', 'reg_date' => '', 'reg_time' => '20:00'];

if (isPost()) {
    csrf_check();
    if (input($_POST, 'action') === 'cancel') {
        $t = tournament_find($conn, (int)($_POST['tournament_id'] ?? 0));
        if ($t && ($isAdmin || (int)$t['owner_id'] === $me)) {
            $back = tournament_cancel($conn, $t);
            flash('success', refunds_ready($conn)
                ? __('Tournament cancelled. Captains who paid were told by text and refunded :amount SAR in all.', ['amount' => halalas_label(max(0, $back))])
                : __('Tournament cancelled. Captains who paid were told by text.'));
        }
        redirect('tournaments.php');
    }
    foreach (['court' => 'court_id', 'name' => 'name', 'date' => 'play_date', 'start' => 'start_time', 'end' => 'end_time',
              'size' => 'team_size', 'teams' => 'max_teams', 'fee' => 'fee', 'reg_date' => 'register_date', 'reg_time' => 'register_time'] as $k => $field) {
        $f[$k] = input($_POST, $field);
    }
    $court = ownedCourt($conn, (int)$f['court']);
    $regBy = valid_date($f['reg_date']) && valid_time($f['reg_time']) ? new DateTimeImmutable($f['reg_date'] . ' ' . $f['reg_time']) : null;
    if (!$court) {
        $error = __('Choose one of your courts.');
    } elseif ($f['name'] === '' || mb_strlen($f['name']) > 100) {
        $error = __('Give the tournament a name (up to 100 characters).');
    } elseif (($why = validate_slot($f['date'], $f['start'], $f['end'])) !== '') {
        $error = $why;
    } elseif (!ctype_digit($f['size']) || (int)$f['size'] < 1 || (int)$f['size'] > 15) {
        $error = __('Players per team must be between 1 and 15.');
    } elseif (!ctype_digit($f['teams']) || (int)$f['teams'] < 2 || (int)$f['teams'] > TOURNAMENT_MAX_TEAMS) {
        $error = __('Teams must be between 2 and :max.', ['max' => TOURNAMENT_MAX_TEAMS]);
    } elseif (!is_numeric($f['fee']) || (float)$f['fee'] < 1 || (float)$f['fee'] > 100000) {
        $error = __('The entry fee per team must be at least 1 SAR.');
    } elseif (!$regBy || $regBy <= new DateTimeImmutable() || $regBy > new DateTimeImmutable($f['date'] . ' ' . normalize_time($f['start']))) {
        $error = __('Registration must close in the future, and no later than the start.');
    } else {
        $start = normalize_time($f['start']); $end = normalize_time($f['end']);
        $conn->begin_transaction();
        try {
            $chk = $conn->prepare("SELECT COUNT(*) AS n FROM bookings WHERE court_id = ? AND booking_date = ? AND start_time < ? AND end_time > ? AND " . slot_busy() . " FOR UPDATE");
            $chk->bind_param("isss", $court['court_id'], $f['date'], $end, $start);
            $chk->execute();
            if ((int)$chk->get_result()->fetch_assoc()['n'] > 0) {
                $conn->rollback();
                $error = __('The court is already booked at that time. Pick another time for the tournament.');
            } else {
                // The court is held for the tournament: a 0 SAR booking in the owner's name.
                $b = $conn->prepare("INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status, payment_id)
                                     VALUES (?, ?, ?, ?, ?, 0, 'confirmed', 'tournament')");
                $b->bind_param("iisss", $me, $court['court_id'], $f['date'], $start, $end);
                $b->execute();
                $bid = (int)$conn->insert_id;
                $fee = payment_amount_halalas($f['fee']);
                $size = (int)$f['size']; $teams = (int)$f['teams']; $reg = $regBy->format('Y-m-d H:i:s');
                $t = $conn->prepare("INSERT INTO tournaments (court_id, owner_id, booking_id, name, play_date, start_time, end_time, team_size, max_teams, fee_halalas, register_by)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $t->bind_param("iiissssiiis", $court['court_id'], $me, $bid, $f['name'], $f['date'], $start, $end, $size, $teams, $fee, $reg);
                $t->execute();
                $tid = (int)$conn->insert_id;
                $conn->commit();
                audit('tournament.opened', ['tournament' => $tid, 'court' => (int)$court['court_id'], 'teams' => $teams, 'fee' => $fee]);
                flash('success', __('Tournament open. Teams can register now; the court is held for it.'));
                redirect('../tournament.php?id=' . $tid);
            }
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            throw $e;
        }
    }
}

$list = $conn->prepare(
    "SELECT t.tournament_id, t.name, t.play_date, t.start_time, t.end_time, t.max_teams, t.fee_halalas, t.status, c.name AS court_name,
            (SELECT COUNT(*) FROM tournament_teams x WHERE x.tournament_id = t.tournament_id AND x.status = 'paid') AS paid
     FROM tournaments t JOIN courts c ON c.court_id = t.court_id
     WHERE (? = 1 OR t.owner_id = ?) ORDER BY t.play_date DESC, t.start_time"
);
$adm = $isAdmin ? 1 : 0;
$list->bind_param("ii", $adm, $me);
$list->execute();
$rows = '';
foreach ($list->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
    $rows .= view('owner/tournament_row.html', [
        'id' => (int)$t['tournament_id'], 'name' => $t['name'], 'court' => $t['court_name'], 'date' => $t['play_date'],
        'time' => time_range($t['start_time'], $t['end_time']), 'teams' => $t['paid'] . ' / ' . $t['max_teams'],
        'fee' => halalas_label((int)$t['fee_halalas']), 'status_class' => $t['status'] === 'open' ? 'confirmed' : 'cancelled',
        'status' => $t['status'] === 'open' ? __('Open') : __('Cancelled'),
        'cancel' => raw($t['status'] === 'open' && $t['play_date'] >= date('Y-m-d')
            ? post_button('tournaments.php', ['action' => 'cancel', 'tournament_id' => $t['tournament_id']], __('Cancel'), 'btn btn-danger btn-sm',
                          __('Cancel this tournament? Captains who paid are told by text.'))->html : ''),
    ])->html;
}
if ($rows === '') $rows = '<tr><td colspan="7" class="muted">' . e(__('No tournaments yet.')) . '</td></tr>';

$cs = $conn->prepare("SELECT court_id, name FROM courts WHERE (? = 1 OR owner_id = ?) AND status = 'available' ORDER BY name");
$cs->bind_param("ii", $adm, $me);
$cs->execute();
$courts = '';
foreach ($cs->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
    $courts .= '<option value="' . (int)$c['court_id'] . '"' . ((string)$c['court_id'] === $f['court'] ? ' selected' : '') . '>' . e($c['name']) . '</option>';
}

render_page('Tournaments', view('owner/tournaments.html', [
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'rows' => raw($rows), 'courts' => raw($courts), 'csrf' => csrf_field(),
    'f_name' => $f['name'], 'f_date' => $f['date'], 'f_start' => $f['start'], 'f_end' => $f['end'], 'f_size' => $f['size'],
    'f_teams' => $f['teams'], 'f_fee' => $f['fee'], 'f_reg_date' => $f['reg_date'], 'f_reg_time' => $f['reg_time'],
    'max_teams' => TOURNAMENT_MAX_TEAMS, 'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
]), '../');
