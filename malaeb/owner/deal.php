<?php
// owner/deal.php — turn a court's last-minute price on or off
// (includes/lastminute.php). POST only, from the owner dashboard.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');
if (!isPost() || !lastminute_ready($conn)) redirect('dashboard.php');
csrf_check();
$on = lastminute_toggle($conn, (int)($_POST['court_id'] ?? 0), isAdmin() ? null : (int)$_SESSION['user_id']);
if ($on === null) flash('error', __('Nothing changed.'));
else flash('success', $on ? __('Last-minute price on: a free hour that starts within :mins minutes costs :pct% less.', ['mins' => LAST_MINUTE_MINUTES, 'pct' => LAST_MINUTE_PERCENT])
                          : __('Last-minute price off for this court.'));
redirect('dashboard.php');
