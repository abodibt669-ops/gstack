<?php
// deals.php — a player turns last-minute alerts on or off
// (includes/lastminute.php). POST only, from My Bookings.
require_once __DIR__ . '/bootstrap.php';
requireLogin();
if (!isPost() || !lastminute_ready($conn)) redirect('my_bookings.php');
csrf_check();
$on = ($_POST['on'] ?? '') === '1';
$why = deal_alerts_set($conn, (int)$_SESSION['user_id'], $on);
$why !== '' ? flash('error', $why)
            : flash('success', $on ? __('You will get a text when a court near you has a last-minute price, at most :n a day.', ['n' => LAST_MINUTE_ALERTS_PER_DAY])
                                   : __('Last-minute alerts off.'));
redirect('my_bookings.php');
