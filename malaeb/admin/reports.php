<?php
// admin/reports.php — reports players made about other players (block.php).
require_once __DIR__ . '/../bootstrap.php';
requireAdmin('../');
if (!social_ready($conn)) redirect('dashboard.php');
if (isPost()) {
    csrf_check();
    $id = (int)($_POST['report_id'] ?? 0);
    $u = $conn->prepare("UPDATE player_reports SET status = 'closed' WHERE report_id = ?");
    $u->bind_param("i", $id);
    $u->execute();
    if ($u->affected_rows) audit('admin.report_closed', ['report' => $id]);
    redirect('reports.php');
}
$rows = '';
foreach ($conn->query("SELECT r.*, a.full_name AS reporter, b.full_name AS reported FROM player_reports r
                       JOIN users a ON a.user_id = r.reporter_id JOIN users b ON b.user_id = r.reported_id
                       WHERE r.status = 'open' ORDER BY r.created_at DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC) as $r) {
    $rows .= view('partials/admin_report_row.html', [
        'when' => substr($r['created_at'], 0, 16), 'reported' => $r['reported'], 'reported_id' => (int)$r['reported_id'],
        'reporter' => $r['reporter'], 'reason' => __(REPORT_REASONS[$r['reason']] ?? $r['reason']), 'note' => $r['note'] ?? '',
        'close' => post_button('reports.php', ['report_id' => (int)$r['report_id']], __('Close'), 'btn btn-dark btn-sm'),
    ])->html;
}
if ($rows === '') $rows = '<tr><td colspan="5" class="muted">' . e(__('No open reports.')) . '</td></tr>';
render_page('Reports', view('admin/reports.html', ['rows' => raw($rows)]), '../');
