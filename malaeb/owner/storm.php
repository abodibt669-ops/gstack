<?php
// owner/storm.php — mark a dust storm on your courts (includes/storms.php):
// players booked in it get a text and can move their booking for free. An
// admin can mark it on every court at once. Only owners and admins get here.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

if (!storms_ready($conn)) {
    flash('error', __('Dust storms are not switched on yet on this server.'));
    redirect('dashboard.php');
}
$isAdmin = isAdmin();
$me = (int)$_SESSION['user_id'];
$q = $conn->prepare($isAdmin ? "SELECT court_id, name FROM courts WHERE ? > 0 ORDER BY name" : "SELECT court_id, name FROM courts WHERE owner_id = ? ORDER BY name");
$q->bind_param("i", $me);
$q->execute();
$courts = $q->get_result()->fetch_all(MYSQLI_ASSOC);
$mine = array_map('intval', array_column($courts, 'court_id'));
$error = '';
$f = ['date' => date('Y-m-d'), 'start' => '', 'end' => '', 'courts' => $mine, 'all' => false];

if (isPost()) {
    csrf_check();
    if (($_POST['action'] ?? '') === 'remove') {
        storm_remove($conn, (int)($_POST['storm_id'] ?? 0), $isAdmin ? 0 : $me)
            ? flash('success', __('Storm removed. Bookings already moved stay where they are.'))
            : flash('error', __('That storm was not found.'));
        redirect('storm.php');
    }
    $f = ['date' => input($_POST, 'storm_date'), 'start' => input($_POST, 'start_time'), 'end' => input($_POST, 'end_time'),
          'courts' => array_values(array_intersect($mine, array_map('intval', (array)($_POST['courts'] ?? [])))),
          'all' => $isAdmin && !empty($_POST['all_courts'])];
    $r = storm_add($conn, $f['all'] ? null : $f['courts'], $me, $f['date'], $f['start'], $f['end']);
    if (is_array($r)) {
        flash('success', __('Dust storm marked. Players booked in it can now move for free; :count were sent a text.', ['count' => $r[1]]));
        redirect('storm.php');
    }
    $error = $r;
}

$boxes = '';
foreach ($courts as $c) {
    $boxes .= '<label class="check-line"><input type="checkbox" name="courts[]" value="' . (int)$c['court_id'] . '"'
            . (in_array((int)$c['court_id'], $f['courts'], true) ? ' checked' : '') . '> <bdi>' . e($c['name']) . '</bdi></label>';
}
if ($isAdmin) {
    $boxes = '<label class="check-line"><input type="checkbox" name="all_courts" value="1"' . ($f['all'] ? ' checked' : '') . '> <strong>'
           . e(__('Every court on Wagti')) . '</strong></label>' . $boxes;
}

$rows = '';
foreach (storms_upcoming($conn, $isAdmin ? null : $mine) as $s) {
    $canRemove = $isAdmin || $s['court_id'] !== null;
    $rows .= '<tr><td class="cell-title" data-label="' . e(__('Date')) . '">' . e(ltr_isolate($s['storm_date'])) . '</td>'
           . '<td data-label="' . e(__('Time')) . '"><span class="nw">' . e(time_range($s['start_time'], $s['end_time'])) . '</span></td>'
           . '<td data-label="' . e(__('Court')) . '">' . ($s['court_id'] === null ? e(__('Every court')) : '<bdi>' . e($s['court']) . '</bdi>') . '</td>'
           . '<td class="cell-actions" data-label="' . e(__('Actions')) . '">'
           . ($canRemove ? post_button('storm.php', ['action' => 'remove', 'storm_id' => $s['storm_id']], __('Remove'), 'btn btn-outline btn-sm',
                                       __('Remove this storm? Players can then no longer move for free because of it.'))->html : '<span class="muted">-</span>')
           . '</td></tr>';
}
if ($rows === '') $rows = '<tr><td colspan="4" class="muted">' . e(__('No dust storm marked.')) . '</td></tr>';

render_page('Dust storm', view('owner/storm.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'rows'     => raw($rows),
    'boxes'    => raw($boxes),
    'csrf'     => csrf_field(),
    'intro'    => __('A dust storm on the way? Mark it here. Players booked in that time get a text and can move their booking for free, even close to the time, to any free time up to :days days after it. The move keeps the price they paid.', ['days' => STORM_MOVE_DAYS]),
    'min_date' => date('Y-m-d'),
    'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
    'f_date'   => valid_date($f['date']) ? $f['date'] : '',
    'f_start'  => valid_time($f['start']) ? clock(normalize_time($f['start'])) : '',
    'f_end'    => valid_time($f['end']) ? clock(normalize_time($f['end'])) : '',
]), '../');
