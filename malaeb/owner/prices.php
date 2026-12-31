<?php
// owner/prices.php — prices by time of day on one court: cheaper quiet hours,
// dearer evenings
// (includes/prices.php). Only the court's owner (or an admin) gets here:
// ownedCourt() answers the same "not found" for anyone else.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);
if (!$court || !prices_ready($conn)) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}
$self  = 'prices.php?id=' . $courtId;
$error = '';
$f = ['days' => [], 'start' => '', 'end' => '', 'price' => ''];

if (isPost()) {
    csrf_check();
    if (input($_POST, 'action') === 'delete') {
        $pid = (int)($_POST['price_id'] ?? 0);
        $d = $conn->prepare("DELETE FROM court_prices WHERE price_id = ? AND court_id = ?");
        $d->bind_param("ii", $pid, $courtId);
        $d->execute();
        if ($d->affected_rows) audit('owner.price_removed', ['court' => $courtId, 'price' => $pid]);
        flash('success', __('Price removed.'));
        redirect($self);
    }
    $f['days']  = array_values(array_intersect(PRICE_DAYS, (array)($_POST['days'] ?? [])));
    $f['start'] = input($_POST, 'start_time');
    $f['end']   = input($_POST, 'end_time');
    $f['price'] = input($_POST, 'price_per_hour');
    if (!$f['days']) {
        $error = __('Choose at least one day.');
    } elseif (!valid_time($f['start']) || !valid_time($f['end']) || !on_half_hour($f['start']) || !on_half_hour($f['end'])) {
        $error = __('Times must be on the hour or half hour.');
    } elseif (normalize_time($f['end']) === normalize_time($f['start'])) {
        // An end before the start runs past midnight (22:00 to 02:00).
        $error = __('End time must be after start time.');
    } elseif (!is_numeric($f['price']) || (float)$f['price'] <= 0 || abs((float)$f['price'] - (float)$court['price_per_hour']) < 0.005
              || (float)$f['price'] > PRICE_RULE_MAX_TIMES * (float)$court['price_per_hour']) {
        $error = __('The price for these hours must be more than 0, not the court\'s own price (:price SAR), and at most :times times it.',
                    ['price' => number_format((float)$court['price_per_hour'], 0), 'times' => PRICE_RULE_MAX_TIMES]);
    } else {
        $days = implode(',', $f['days']);
        $s = normalize_time($f['start']); $e2 = slot_end($s, $f['end']); $p = round((float)$f['price'], 2);
        $ins = $conn->prepare("INSERT INTO court_prices (court_id, days, start_time, end_time, price_per_hour) VALUES (?, ?, ?, ?, ?)");
        $ins->bind_param("isssd", $courtId, $days, $s, $e2, $p);
        $ins->execute();
        audit('owner.price_added', ['court' => $courtId, 'days' => $days, 'from' => $s, 'to' => $e2, 'price' => $p]);
        flash('success', __('Price saved. New bookings in those hours get this price; bookings already made keep theirs.'));
        redirect($self);
    }
}

$rows = '';
foreach (court_price_rules($conn, $courtId) as $r) {
    $rows .= view('owner/price_row.html', [
        'days'  => price_days_label($r['days']),
        'time'  => time_range($r['start_time'], $r['end_time']),
        'price' => number_format((float)$r['price_per_hour'], 2),
        'delete'=> post_button($self, ['action' => 'delete', 'price_id' => $r['price_id'], 'court_id' => $courtId],
                               __('Remove'), 'btn btn-danger btn-sm', __('Remove this price?')),
    ])->html;
}
if ($rows === '') $rows = '<tr><td colspan="4" class="muted">' . e(__('No prices by time of day yet: every hour costs the court\'s price.')) . '</td></tr>';

$boxes = '';
foreach (PRICE_DAYS as $d) {
    $boxes .= '<label class="day-box"><input type="checkbox" name="days[]" value="' . $d . '"'
            . (in_array($d, $f['days'], true) ? ' checked' : '') . '> ' . e(__(PRICE_DAY_NAMES[$d])) . '</label>';
}

render_page('Prices by time of day', view('owner/prices.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'court'    => $court['name'],
    'base'     => number_format((float)$court['price_per_hour'], 0),
    'rows'     => raw($rows),
    'boxes'    => raw($boxes),
    'court_id' => $courtId,
    'f_start'  => $f['start'], 'f_end' => $f['end'], 'f_price' => $f['price'],
    'csrf'     => csrf_field(),
]), '../');
