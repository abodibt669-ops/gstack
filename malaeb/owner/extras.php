<?php
// owner/extras.php — what one court offers with a booking (rackets, balls,
// water...) and the price of each (includes/extras.php). Only the court's
// owner (or an admin) gets here: ownedCourt() answers "not found" otherwise.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);
if (!$court) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}
if (!extras_ready($conn)) {
    flash('error', __('Extras are not switched on yet on this server.'));
    redirect('dashboard.php');
}
$self  = 'extras.php?id=' . $courtId;
$error = '';
$have  = [];
foreach (court_extras($conn, $courtId, false) as $x) $have[$x['kind']] = $x;

if (isPost()) {
    csrf_check();
    $rows = [];
    foreach (EXTRA_KINDS as $kind => $label) {
        $on    = !empty($_POST['on_' . $kind]);
        $price = input($_POST, 'price_' . $kind);
        $max   = (int)($_POST['max_' . $kind] ?? 10);
        if ($on && (!is_numeric($price) || (float)$price <= 0 || (float)$price > 1000)) {
            $error = __('Give :name a price between 1 and 1000 SAR, or untick it.', ['name' => __($label)]);
            break;
        }
        $rows[$kind] = [$on ? 1 : 0, is_numeric($price) ? round((float)$price, 2) : (float)($have[$kind]['price'] ?? 0), max(1, min(20, $max))];
    }
    if ($error === '') {
        // An extra that is switched off keeps its row, so bookings already made
        // with it still say what they came with.
        $up = $conn->prepare("INSERT INTO court_extras (court_id, kind, price, max_qty, active) VALUES (?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE price = VALUES(price), max_qty = VALUES(max_qty), active = VALUES(active)");
        foreach ($rows as $kind => [$on, $price, $max]) {
            if (!$on && !isset($have[$kind])) continue;
            $up->bind_param("isdii", $courtId, $kind, $price, $max, $on);
            $up->execute();
        }
        audit('owner.extras_saved', ['court' => $courtId, 'on' => array_keys(array_filter($rows, fn($r) => $r[0] === 1))]);
        flash('success', __('Extras saved. Players see them on the booking page.'));
        redirect($self);
    }
}

$list = '';
foreach (EXTRA_KINDS as $kind => $label) {
    $x  = $have[$kind] ?? null;
    $on = isPost() ? !empty($_POST['on_' . $kind]) : ($x && (int)$x['active'] === 1);
    $list .= view('owner/extra_row.html', [
        'kind'    => $kind,
        'name'    => __($label),
        'checked' => raw($on ? ' checked' : ''),
        'price'   => isPost() ? input($_POST, 'price_' . $kind) : ($x ? rtrim(rtrim(number_format((float)$x['price'], 2, '.', ''), '0'), '.') : ''),
        'max'     => isPost() ? max(1, min(20, (int)($_POST['max_' . $kind] ?? 10))) : (int)($x['max_qty'] ?? 10),
    ])->html;
}

render_page('Extras', view('owner/extras.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'court'    => $court['name'],
    'rows'     => raw($list),
    'court_id' => $courtId,
    'csrf'     => csrf_field(),
]), '../');
