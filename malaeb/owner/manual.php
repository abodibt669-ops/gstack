<?php
// owner/manual.php — add a booking that came by phone, WhatsApp or at the
// door (includes/manual.php), and see or cancel the ones to come. It holds
// the hour like any Wagti booking and shows as paid outside Wagti. Only the
// court's owner (or an admin) gets here.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);
if (!$court) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}
if (!manual_ready($conn)) {
    flash('error', __('Adding bookings is not switched on yet on this server.'));
    redirect('dashboard.php');
}
$self  = 'manual.php?id=' . $courtId;
$error = '';
$f = ['date' => input($_GET, 'date'), 'start' => input($_GET, 'start'), 'end' => input($_GET, 'end'),
      'name' => '', 'phone' => '', 'via' => 'whatsapp', 'price' => ''];

if (isPost()) {
    csrf_check();
    if (($_POST['action'] ?? '') === 'cancel') {
        manual_cancel($conn, (int)($_POST['booking_id'] ?? 0), isAdmin() ? 0 : (int)$_SESSION['user_id'])
            ? flash('success', __('Booking cancelled. The time is free to book again.'))
            : flash('error', __('That booking was not found, or its time has passed.'));
        redirect($self);
    }
    $f = ['date' => input($_POST, 'booking_date'), 'start' => input($_POST, 'start_time'), 'end' => input($_POST, 'end_time'),
          'name' => input($_POST, 'guest_name'), 'phone' => input($_POST, 'guest_phone'), 'via' => input($_POST, 'came_by'),
          'price' => input($_POST, 'price')];
    $r = manual_add($conn, $court, (int)$_SESSION['user_id'], $f);
    if (is_int($r)) {
        flash('success', __('Booking added. Nobody can book this time on Wagti now.'));
        redirect($self);
    }
    $error = $r;
}

$rows = '';
foreach (manual_upcoming($conn, $courtId) as $b) {
    $rows .= view('owner/manual_row.html', [
        'date'  => ltr_isolate($b['booking_date']),
        'time'  => time_range($b['start_time'], $b['end_time']),
        'name'  => $b['guest_name'],
        'phone' => $b['guest_phone'] ? ltr_isolate($b['guest_phone']) : '',
        'via'   => __(CAME_BY[$b['came_by']] ?? 'By phone'),
        'price' => number_format((float)$b['total_price'], 2),
        'cancel'=> post_button($self, ['action' => 'cancel', 'booking_id' => $b['booking_id'], 'court_id' => $courtId],
                               __('Cancel'), 'btn btn-danger btn-sm', __('Cancel this booking? The time can then be booked on Wagti.')),
    ])->html;
}
if ($rows === '') $rows = '<tr><td colspan="6" class="muted">' . e(__('No bookings added here yet.')) . '</td></tr>';

$via = '';
foreach (CAME_BY as $k => $label) {
    $via .= '<label class="check-line"><input type="radio" name="came_by" value="' . e($k) . '"' . ($f['via'] === $k ? ' checked' : '') . '> ' . e(__($label)) . '</label>';
}

render_page('Add a booking', view('owner/manual.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'court'    => $court['name'],
    'base'     => number_format((float)$court['price_per_hour'], 0),
    'rows'     => raw($rows),
    'via'      => raw($via),
    'court_id' => $courtId,
    'csrf'     => csrf_field(),
    'min_date' => date('Y-m-d'),
    'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
    'f_date'   => valid_date($f['date']) ? $f['date'] : '',
    'f_start'  => valid_time($f['start']) ? clock(normalize_time($f['start'])) : '',
    'f_end'    => valid_time($f['end']) ? clock(normalize_time($f['end'])) : '',
    'f_name'   => mb_substr($f['name'], 0, 80),
    'f_phone'  => mb_substr($f['phone'], 0, 20),
    'f_price'  => mb_substr($f['price'], 0, 10),
    'hours'    => raw(hours_week_html(court_week($conn, $courtId))),
]), '../');
