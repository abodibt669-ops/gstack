<?php
// owner/closures.php — close a court's hours that were booked by phone or at
// the door, and open them again. A closed hour can't be booked anywhere on
// the site (single, group, weekly, tournament): slot_clash() in
// includes/slots.php counts it like a booking. An hour that already has a
// booking can't be closed. Only the court's owner (or an admin) gets here.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);
if (!$court) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}
if (!closures_ready($conn)) {
    flash('error', __('Closing hours is not switched on yet on this server.'));
    redirect('dashboard.php');
}
$self  = 'closures.php?id=' . $courtId;
$error = '';
$f = ['date' => '', 'start' => '', 'end' => '', 'note' => ''];

if (isPost()) {
    csrf_check();
    if (($_POST['action'] ?? '') === 'open') {
        closure_remove($conn, $courtId, (int)($_POST['closure_id'] ?? 0))
            ? flash('success', __('Open again. Players can book this time now.'))
            : flash('error', __('That closed time was not found.'));
        redirect($self);
    }
    $f = ['date' => input($_POST, 'closed_date'), 'start' => input($_POST, 'start_time'),
          'end' => input($_POST, 'end_time'), 'note' => input($_POST, 'note')];
    $r = closure_add($conn, $courtId, (int)$_SESSION['user_id'], $f['date'], $f['start'], $f['end'], $f['note']);
    if ($r === 'closed_ok') {
        flash('success', __('Closed. Nobody can book this time on Wagti now.'));
        redirect($self);
    }
    $error = match ($r) {
        'booked' => __('Someone has booked (or is paying for) part of this time on Wagti, so it can\'t be closed. Choose a time with no booking.'),
        'closed' => __('Part of this time is closed already.'),
        default  => $r,
    };
}

$rows = '';
foreach (court_closures($conn, $courtId) as $c) {
    $rows .= view('owner/closure_row.html', [
        'date' => ltr_isolate($c['closed_date']),
        'time' => time_range($c['start_time'], $c['end_time']),
        'next' => slot_overnight($c['end_time']) ? __('until the next morning') : '',
        'note' => $c['note'] ?? '',
        'open' => post_button($self, ['action' => 'open', 'closure_id' => $c['closure_id'], 'court_id' => $courtId],
                              __('Open again'), 'btn btn-outline btn-sm', __('Open this time again for booking?')),
    ])->html;
}
if ($rows === '') $rows = '<tr><td colspan="4" class="muted">' . e(__('No closed hours. Every free hour can be booked.')) . '</td></tr>';

render_page('Close hours', view('owner/closures.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'court'    => $court['name'],
    'rows'     => raw($rows),
    'court_id' => $courtId,
    'csrf'     => csrf_field(),
    'min_date' => date('Y-m-d'),
    'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
    'f_date'   => valid_date($f['date']) ? $f['date'] : '',
    'f_start'  => valid_time($f['start']) ? clock($f['start']) : '',
    'f_end'    => valid_time($f['end']) ? clock($f['end']) : '',
    'f_note'   => mb_substr($f['note'], 0, 80),
]), '../');
