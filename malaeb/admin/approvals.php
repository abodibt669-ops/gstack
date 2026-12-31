<?php
// admin/approvals.php — companies (includes/companies.php) and coaches
// (includes/coaches.php) wait here until an admin approves them. Nothing a
// company or coach sends shows to players, or can book on invoice, before.
require_once __DIR__ . '/../bootstrap.php';
requireAdmin('../');

$me = (int)$_SESSION['user_id'];
if (isPost()) {
    csrf_check();
    $kind = $_POST['kind'] ?? ''; $id = (int)($_POST['id'] ?? 0); $to = (string)($_POST['to'] ?? '');
    $ok = $kind === 'company' ? company_review($conn, $id, $me, $to) : ($kind === 'coach' ? coach_review($conn, $id, $me, $to) : false);
    $ok ? flash('success', __('Saved.')) : flash('error', __('Nothing changed.'));
    redirect('approvals.php');
}

$btn = fn(string $kind, int $id, string $to, string $label, string $class, string $q = '') =>
    post_button('approvals.php', ['kind' => $kind, 'id' => $id, 'to' => $to], $label, $class, $q)->html;

$companies = '';
foreach (companies_all($conn) as $c) {
    $id = (int)$c['company_id'];
    $actions = match ($c['status']) {
        'pending'   => $btn('company', $id, 'approved', __('Approve'), 'btn btn-primary btn-sm') . $btn('company', $id, 'rejected', __('Reject'), 'btn btn-danger btn-sm', __('Reject this company?')),
        'approved'  => $btn('company', $id, 'suspended', __('Suspend'), 'btn btn-outline btn-sm', __('Suspend this company? Its booked weeks stay; it can\'t book new ones.')),
        default     => $btn('company', $id, 'approved', __('Approve'), 'btn btn-primary btn-sm'),
    };
    $companies .= '<tr><td class="cell-title" data-label="' . e(__('Company')) . '"><bdi>' . e($c['name']) . '</bdi><span class="muted"> · ' . e(ltr_isolate($c['cr_number'])) . '</span></td>'
                . '<td data-label="' . e(__('Contact')) . '"><bdi>' . e($c['full_name']) . '</bdi> <span class="muted">' . e(ltr_isolate($c['contact_phone'])) . '</span></td>'
                . '<td data-label="' . e(__('Status')) . '">' . e(__(COMPANY_STATUSES[$c['status']])) . ((int)$c['unpaid'] ? ' · ' . e(__(':count unpaid invoices', ['count' => (int)$c['unpaid']])) : '') . '</td>'
                . '<td class="cell-actions" data-label="' . e(__('Actions')) . '"><div class="row-actions">' . $actions . '</div></td></tr>';
}
$coaches = '';
if (coaches_ready($conn)) foreach ($conn->query("SELECT k.*, u.full_name, u.phone FROM coaches k JOIN users u ON u.user_id = k.user_id ORDER BY k.status = 'pending' DESC, k.created_at DESC") as $k) {
    $id = (int)$k['coach_id'];
    $actions = match ($k['status']) {
        'pending'  => $btn('coach', $id, 'approved', __('Approve'), 'btn btn-primary btn-sm') . $btn('coach', $id, 'rejected', __('Reject'), 'btn btn-danger btn-sm', __('Reject this coach?')),
        'rejected' => $btn('coach', $id, 'approved', __('Approve'), 'btn btn-primary btn-sm'),
        default    => $btn('coach', $id, 'rejected', __('Take off'), 'btn btn-outline btn-sm', __('Take this coach off Wagti? Sessions already booked stay.')),
    };
    $coaches .= '<tr><td class="cell-title" data-label="' . e(__('Coach')) . '"><bdi>' . e($k['full_name']) . '</bdi> <span class="muted">' . e(ltr_isolate((string)$k['phone'])) . '</span></td>'
              . '<td data-label="' . e(__('Sports')) . '">' . e(implode(' · ', array_map('__', explode(',', $k['sports'])))) . '</td>'
              . '<td data-label="' . e(__('Fee')) . '">' . e(number_format((float)$k['fee_per_hour'], 0)) . ' ' . e(__('SAR/hr')) . '</td>'
              . '<td data-label="' . e(__('About')) . '">' . e($k['bio']) . ($k['district'] ? ' <span class="muted">· ' . e(__($k['district'])) . '</span>' : '') . '</td>'
              . '<td data-label="' . e(__('Status')) . '">' . e(__(COACH_STATUSES[$k['status']])) . '</td>'
              . '<td class="cell-actions" data-label="' . e(__('Actions')) . '"><div class="row-actions">' . $actions . '</div></td></tr>';
}

render_page('Approvals', view('admin/approvals.html', [
    'alerts'    => take_flash(),
    'companies' => raw($companies ?: '<tr><td colspan="4" class="muted">' . e(__('No companies yet.')) . '</td></tr>'),
    'coaches'   => raw($coaches ?: '<tr><td colspan="6" class="muted">' . e(__('No coaches yet.')) . '</td></tr>'),
]), '../');
