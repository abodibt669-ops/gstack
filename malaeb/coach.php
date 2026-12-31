<?php
// coach.php — coach with the court (includes/coaches.php): sign up as a
// coach, change the details, pause, and see the sessions booked with you.
// Wagti's admin approves a coach before players are offered them.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

if (!coaches_ready($conn)) {
    flash('error', __('Coaches are not switched on yet on this server.'));
    redirect('index.php');
}
$me = (int)$_SESSION['user_id'];
$coach = coach_of_user($conn, $me);
$error = '';
$f = $coach ? ['sports' => explode(',', $coach['sports']), 'fee' => (string)(float)$coach['fee_per_hour'], 'district' => (string)$coach['district'], 'bio' => $coach['bio']]
            : ['sports' => [], 'fee' => '', 'district' => '', 'bio' => ''];

if (isPost()) {
    csrf_check();
    $action = $_POST['action'] ?? 'save';
    if ($coach && in_array($action, ['pause', 'resume'], true)) {
        coach_pause($conn, $me, $action === 'pause')
            ? flash('success', $action === 'pause' ? __('Paused. Players are not offered you until you come back.') : __('Welcome back. Players can book you again.'))
            : flash('error', __('Nothing changed.'));
        redirect('coach.php');
    }
    $f = ['sports' => (array)($_POST['sports'] ?? []), 'fee' => input($_POST, 'fee_per_hour'), 'district' => input($_POST, 'district'), 'bio' => input($_POST, 'bio')];
    $error = coach_save($conn, $me, $f);
    if ($error === '') {
        flash('success', $coach && $coach['status'] === 'approved' ? __('Saved.') : __('Thank you. Wagti checks new coaches first; you get a text when you are approved.'));
        redirect('coach.php');
    }
}

$boxes = '';
foreach (SPORTS as $s) {
    $boxes .= '<label class="check-line"><input type="checkbox" name="sports[]" value="' . e($s) . '"' . (in_array($s, $f['sports'], true) ? ' checked' : '') . '> ' . e(__($s)) . '</label>';
}
$districts = '<option value="">' . e(__('Choose your district')) . '</option>';
foreach (array_keys(DISTRICTS) as $d) $districts .= '<option value="' . e($d) . '"' . ($f['district'] === $d ? ' selected' : '') . '>' . e(__($d)) . '</option>';

$sessions = '';
if ($coach) foreach (coach_sessions($conn, (int)$coach['coach_id']) as $s) {
    $sessions .= '<tr><td class="cell-title" data-label="' . e(__('Court')) . '"><bdi>' . e($s['court']) . '</bdi></td>'
               . '<td data-label="' . e(__('Date')) . '">' . e(ltr_isolate($s['booking_date'])) . '</td>'
               . '<td data-label="' . e(__('Time')) . '"><span class="nw">' . e(time_range($s['start_time'], $s['end_time'])) . '</span></td>'
               . '<td data-label="' . e(__('Player')) . '"><bdi>' . e($s['player']) . '</bdi></td>'
               . '<td data-label="' . e(__('Fee')) . '">' . e(number_format((float)$s['fee'], 2)) . ' ' . e(__('SAR')) . '</td>'
               . '<td data-label="' . e(__('Status')) . '"><span class="status-' . e($s['status']) . '">' . e($s['status'] === 'confirmed' ? __('Confirmed') : __('Paying now')) . '</span></td></tr>';
}

$state = '';
if ($coach) {
    $state = '<p class="coach-state status-' . e($coach['status'] === 'approved' ? 'confirmed' : ($coach['status'] === 'rejected' ? 'cancelled' : 'pending')) . '">'
           . e(__(COACH_STATUSES[$coach['status']])) . '</p>';
    if ($coach['status'] === 'approved') $state .= post_button('coach.php', ['action' => 'pause'], __('Pause'), 'btn btn-outline btn-sm', __('Pause? Players will not be offered you until you come back.'))->html;
    if ($coach['status'] === 'paused') $state .= post_button('coach.php', ['action' => 'resume'], __('Come back'), 'btn btn-primary btn-sm')->html;
}

render_page('Coach with the court', view('coach.html', [
    'alerts'   => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'state'    => raw($state),
    'csrf'     => csrf_field(),
    'boxes'    => raw($boxes),
    'districts'=> raw($districts),
    'f_fee'    => mb_substr($f['fee'], 0, 8),
    'f_bio'    => mb_substr($f['bio'], 0, 200),
    'fee_min'  => COACH_FEE_MIN, 'fee_max' => COACH_FEE_MAX,
    'submit'   => $coach ? __('Save') : __('Send for approval'),
    'sessions' => raw($coach ? view('coach_sessions.html', ['rows' => raw($sessions ?: '<tr><td colspan="6" class="muted">' . e(__('No sessions booked yet.')) . '</td></tr>')])->html : ''),
]));
