<?php
// owner/hours.php — when a court opens and closes on each day of the week:
// a day off, and hours past midnight (4 PM to 3 AM) included. No booking
// outside them anywhere on the site: slot_clash() in includes/slots.php
// refuses it, and the nearest free time follows them. Bookings made before a
// change stay valid; the page lists the ones that now fall outside. A court
// with no set hours can be booked at any time. Only the court's owner (or an
// admin) gets here.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);
if (!$court) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}
if (!hours_ready($conn)) {
    flash('error', __('Opening hours are not switched on yet on this server.'));
    redirect('dashboard.php');
}
$self  = 'hours.php?id=' . $courtId;
$error = '';
$week  = court_week($conn, $courtId);
// The form: what is saved, or a start to change (8 AM to midnight) when nothing is.
$form = [];
$weekly = hours_weekly_set($week);
foreach (range(0, 6) as $w) {
    $h = $weekly ? $week[$w] : [480, 1440];
    $form[$w] = ['closed' => $weekly && !$h, 'opens' => $h ? clock(slot_time($h[0])) : '', 'closes' => $h ? clock(slot_time($h[1])) : ''];
}

if (isPost()) {
    csrf_check();
    $action = $_POST['action'] ?? 'save';
    // Special hours (Ramadan, Eid) on top of the week.
    $special = special_ready($conn);
    if ($special && $action === 'special_add') {
        $sf = ['kind' => input($_POST, 'kind'), 'from' => input($_POST, 'from_date'), 'to' => input($_POST, 'to_date'),
               'closed' => !empty($_POST['sp_closed']), 'opens' => input($_POST, 'sp_opens'), 'closes' => input($_POST, 'sp_closes')];
        $err = special_add($conn, $courtId, $sf);
        if ($err === '') {
            $out = count(hours_outside_bookings($conn, $courtId));
            flash('success', __('Special hours saved. On those days players can only book inside them.')
                . ($out ? ' ' . __(':count upcoming bookings fall outside the new hours. They stay booked: see them below.', ['count' => $out]) : ''));
        } else {
            flash('error', $err);
            $_SESSION['special_form'] = $sf;
        }
        redirect($self . '#special');
    }
    if ($special && $action === 'special_remove') {
        special_remove($conn, $courtId, (int)($_POST['special_id'] ?? 0))
            ? flash('success', __('Special hours removed. Those days follow the weekly hours again.'))
            : flash('error', __('Those special hours were not found.'));
        redirect($self . '#special');
    }
    if ($action === 'clear') {
        hours_clear($conn, $courtId);
        flash('success', __('Hours removed. Players can book this court at any time again.'));
        redirect($self);
    }
    $sent = is_array($_POST['day'] ?? null) ? $_POST['day'] : [];
    foreach (range(0, 6) as $w) {
        $d = is_array($sent[$w] ?? null) ? $sent[$w] : [];
        $form[$w] = ['closed' => !empty($d['closed']), 'opens' => input($d, 'opens'), 'closes' => input($d, 'closes')];
    }
    // "The same every day": the first day's hours for all seven.
    if ($action === 'same') foreach (range(1, 6) as $w) $form[$w] = $form[0];
    $error = hours_save($conn, $courtId, $form);
    if ($error === '') {
        $out = count(hours_outside_bookings($conn, $courtId));
        flash('success', __('Opening hours saved. Players can only book inside them now.')
            . ($out ? ' ' . __(':count upcoming bookings fall outside the new hours. They stay booked: see them below.', ['count' => $out]) : ''));
        redirect($self);
    }
}

$days = '';
foreach (weekday_names() as $w => $name) {
    $days .= view('owner/hours_day.html', [
        'w'       => $w,
        'day'     => __($name),
        'opens'   => valid_time($form[$w]['opens']) ? substr($form[$w]['opens'], 0, 5) : '',
        'closes'  => valid_time($form[$w]['closes']) ? substr($form[$w]['closes'], 0, 5) : '',
        'checked' => raw($form[$w]['closed'] ? ' checked' : ''),
    ])->html;
}

$outRows = '';
foreach (hours_outside_bookings($conn, $courtId) as $b) {
    $outRows .= '<tr><td data-label="' . e(__('Date')) . '">' . e(ltr_isolate($b['booking_date'])) . '</td>'
              . '<td data-label="' . e(__('Time')) . '"><span class="nw">' . e(time_range($b['start_time'], $b['end_time'])) . '</span></td>'
              . '<td data-label="' . e(__('Player')) . '"><bdi>' . e($b['customer']) . '</bdi></td>'
              . '<td data-label="' . e(__('Status')) . '">' . e($b['status'] === 'confirmed' ? __('Confirmed') : __('Paying now')) . '</td></tr>';
}

$specialHtml = '';
if (special_ready($conn)) {
    $sf = $_SESSION['special_form'] ?? ['kind' => 'ramadan', 'from' => '', 'to' => '', 'closed' => false, 'opens' => '20:00', 'closes' => '03:00'];
    unset($_SESSION['special_form']);
    $kinds = '';
    foreach (SPECIAL_KINDS as $k => $label) $kinds .= '<option value="' . e($k) . '"' . ($sf['kind'] === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
    $list = '';
    foreach ($week['special'] ?? [] as $sp) {
        if ($sp['to'] < date('Y-m-d')) continue;
        $list .= '<tr><td class="cell-title" data-label="' . e(__('For')) . '">' . e(__(SPECIAL_KINDS[$sp['kind']])) . '</td>'
               . '<td data-label="' . e(__('Days')) . '"><span class="nw">' . e(date_range_words($sp['from'], $sp['to'])) . '</span></td>'
               . '<td data-label="' . e(__('Hours')) . '"><span class="nw">' . e(hours_words($sp['h'])) . '</span></td>'
               . '<td class="cell-actions" data-label="' . e(__('Actions')) . '">'
               . post_button($self, ['action' => 'special_remove', 'special_id' => $sp['id'], 'court_id' => $courtId], __('Remove'), 'btn btn-outline btn-sm',
                             __('Remove these special hours? Those days follow the weekly hours again.'))->html . '</td></tr>';
    }
    $specialHtml = view('owner/hours_special.html', [
        'court_id' => $courtId, 'csrf' => csrf_field(), 'kinds' => raw($kinds),
        'rows'     => raw($list ?: '<tr><td colspan="4" class="muted">' . e(__('None yet. Every day follows the weekly hours.')) . '</td></tr>'),
        'min_date' => date('Y-m-d'),
        'max_date' => (new DateTimeImmutable('today'))->modify('+400 days')->format('Y-m-d'),
        'f_from'   => valid_date($sf['from']) ? $sf['from'] : '', 'f_to' => valid_date($sf['to']) ? $sf['to'] : '',
        'f_opens'  => valid_time($sf['opens']) ? substr(normalize_time($sf['opens']), 0, 5) : '',
        'f_closes' => valid_time($sf['closes']) ? substr(normalize_time($sf['closes']), 0, 5) : '',
        'closed'   => raw($sf['closed'] ? ' checked' : ''),
    ])->html;
}

render_page('Opening hours', view('owner/hours.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'court'    => $court['name'],
    'court_id' => $courtId,
    'csrf'     => csrf_field(),
    'days'     => raw($days),
    'special'  => raw($specialHtml),
    'state'    => $weekly ? __('Players can only book inside these hours.') : __('No hours set yet: players can book this court at any time. Set the hours and save.'),
    'clear'    => raw($weekly ? post_button($self, ['action' => 'clear', 'court_id' => $courtId], __('Remove the hours'), 'btn btn-outline btn-sm',
                                          __('Remove the opening hours? Players could then book this court at any time.'))->html : ''),
    'outside'  => raw($outRows === '' ? '' : view('owner/hours_outside.html', ['rows' => raw($outRows)])->html),
]), '../');
