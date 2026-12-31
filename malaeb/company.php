<?php
// company.php — company packages (includes/companies.php): sign a company
// up, and once the admin approves it, book a court every week for the staff,
// see the weeks to come and pay the monthly invoice.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

if (!companies_ready($conn)) {
    flash('error', __('Company packages are not switched on yet on this server.'));
    redirect('index.php');
}
$me = (int)$_SESSION['user_id'];
companies_invoice($conn);              // with no schedule, opening the page makes last month's invoice
$company = company_of_user($conn, $me);
$error = '';
$f = ['name' => '', 'cr' => '', 'phone' => '', 'court' => (int)($_GET['court_id'] ?? 0), 'date' => '', 'start' => '', 'end' => '', 'weeks' => 8];

if (isPost()) {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'apply') {
        $f = ['name' => input($_POST, 'company_name'), 'cr' => input($_POST, 'cr_number'), 'phone' => input($_POST, 'contact_phone')] + $f;
        $error = company_apply($conn, $me, $f);
        if ($error === '') {
            flash('success', __('Thank you. Wagti checks the company and approves it, usually within a working day. Then you can book.'));
            redirect('company.php');
        }
    } elseif ($company && $action === 'book') {
        $f = ['court' => (int)($_POST['court_id'] ?? 0), 'date' => input($_POST, 'booking_date'), 'start' => input($_POST, 'start_time'),
              'end' => input($_POST, 'end_time'), 'weeks' => (int)($_POST['weeks'] ?? 0)] + $f;
        $c = $conn->prepare("SELECT court_id, name, sport_type, price_per_hour FROM courts WHERE court_id = ? AND status = 'available' AND is_published = 1");
        $c->bind_param("i", $f['court']);
        $c->execute();
        $court = $c->get_result()->fetch_assoc();
        $r = $court ? company_book($conn, $company, $court, $f['date'], $f['start'], $f['end'], $f['weeks']) : __('Please choose a court.');
        if (is_array($r)) {
            flash('success', __('Booked: :count weeks at :court. They go on your monthly invoice.', ['count' => count($r['booked']), 'court' => $court['name']])
                . ($r['skipped'] ? ' ' . __('These weeks were taken and are not booked: :dates.', ['dates' => implode(', ', array_map('ltr_isolate', $r['skipped']))]) : ''));
            redirect('company.php');
        }
        $error = $r;
    } elseif ($company && in_array($action, ['cancel', 'cancel_all'], true)) {
        $n = company_cancel($conn, (int)$company['company_id'], (int)($_POST['booking_id'] ?? 0), $action === 'cancel_all');
        $n ? flash('success', __(':count weeks called off. They are not on the invoice.', ['count' => $n]))
           : flash('error', __('Nothing was called off: a week can be called off up to :hours hours before.', ['hours' => COMPANY_CANCEL_HOURS]));
        redirect('company.php');
    }
}

$alerts = take_flash()->html . ($error ? alert_error($error)->html : '');
if (!$company || $company['status'] === 'rejected') {
    $content = view('company_apply.html', [
        'alerts' => raw($alerts . ($company ? alert_error(__('Your company was not approved. Check the details and send them again.'))->html : '')),
        'csrf' => csrf_field(), 'f_name' => $f['name'] ?: ($company['name'] ?? ''), 'f_cr' => $f['cr'] ?: ($company['cr_number'] ?? ''),
        'f_phone' => $f['phone'] ?: ($company['contact_phone'] ?? ''),
        'how' => __('Book a court every week for your staff and pay one invoice a month. Weeks can be called off for free up to :hours hours before. Invoices are due :days days after the month ends.',
                    ['hours' => COMPANY_CANCEL_HOURS, 'days' => COMPANY_INVOICE_DAYS]),
    ]);
    render_page('Company packages', $content);
    return;
}
if ($company['status'] !== 'approved') {
    $content = view('partials/message.html', ['body' => raw($alerts . '<div class="card form-card"><h1>' . e($company['name']) . '</h1><p class="muted">'
        . e($company['status'] === 'pending' ? __('Waiting for approval. Wagti checks the company first; you get a text when it is approved.')
                                              : __('This company is suspended. Contact Wagti to book again.')) . '</p></div>')]);
    render_page('Company packages', $content);
    return;
}

$cid = (int)$company['company_id'];
$courtOpts = '';
foreach ($conn->query("SELECT court_id, name, sport_type FROM courts WHERE status = 'available' AND is_published = 1 ORDER BY sport_type, name") as $c) {
    $courtOpts .= '<option value="' . (int)$c['court_id'] . '"' . ($f['court'] === (int)$c['court_id'] ? ' selected' : '') . '>' . e(__($c['sport_type'])) . ' · ' . e($c['name']) . '</option>';
}
$weekOpts = '';
foreach ([4, 8, 12, 26] as $w) if ($w <= COMPANY_MAX_WEEKS) $weekOpts .= '<option value="' . $w . '"' . ($f['weeks'] === $w ? ' selected' : '') . '>' . e(__(':count weeks', ['count' => $w])) . '</option>';

$rows = '';
foreach (company_upcoming($conn, $cid) as $b) {
    $can = company_can_cancel($b['booking_date'], $b['start_time']);
    $rows .= '<tr><td class="cell-title" data-label="' . e(__('Court')) . '"><bdi>' . e($b['court']) . '</bdi></td>'
           . '<td data-label="' . e(__('Date')) . '">' . e(ltr_isolate($b['booking_date'])) . '</td>'
           . '<td data-label="' . e(__('Time')) . '"><span class="nw">' . e(time_range($b['start_time'], $b['end_time'])) . '</span></td>'
           . '<td data-label="' . e(__('Price')) . '">' . e(number_format((float)$b['total_price'], 2)) . ' ' . e(__('SAR')) . '</td>'
           . '<td class="cell-actions" data-label="' . e(__('Actions')) . '"><div class="row-actions">'
           . ($can ? post_button('company.php', ['action' => 'cancel', 'booking_id' => $b['booking_id']], __('Call off'), 'btn btn-outline btn-sm', __('Call off this week? It will not be on the invoice.'))->html
                   . post_button('company.php', ['action' => 'cancel_all', 'booking_id' => $b['booking_id']], __('Stop weekly'), 'btn btn-danger btn-sm', __('Call off every week to come (those :hours hours or more away)?', ['hours' => COMPANY_CANCEL_HOURS]))->html
                   : '<span class="muted">' . e(__('On the invoice')) . '</span>')
           . '</div></td></tr>';
}
if ($rows === '') $rows = '<tr><td colspan="5" class="muted">' . e(__('No weeks booked yet.')) . '</td></tr>';

$inv = '';
foreach (company_invoices($conn, $cid) as $i) {
    $late = $i['status'] === 'unpaid' && $i['due_date'] < date('Y-m-d');
    $inv .= '<tr><td class="cell-title" data-label="' . e(__('Month')) . '">' . e(ltr_isolate($i['month'])) . '</td>'
          . '<td data-label="' . e(__('Weeks')) . '">' . (int)$i['weeks'] . '</td>'
          . '<td data-label="' . e(__('Amount')) . '">' . e(halalas_label(invoice_due_halalas($i))) . ' ' . e(__('SAR'))
          . ((float)$i['discount'] > 0 ? ' <span class="muted">(' . e(__(':sar off', ['sar' => number_format((float)$i['discount'], 2)])) . ')</span>' : '') . '</td>'
          . '<td data-label="' . e(__('Status')) . '"><span class="status-' . ($i['status'] === 'paid' ? 'confirmed' : ($late ? 'cancelled' : 'pending')) . '">'
          . e($i['status'] === 'paid' ? __('Paid') : ($late ? __('Overdue') : __('Due by :date', ['date' => ltr_isolate($i['due_date'])]))) . '</span></td>'
          . '<td class="cell-actions" data-label="' . e(__('Actions')) . '">'
          . ($i['status'] === 'unpaid' ? '<a class="btn btn-primary btn-sm" href="company_pay.php?invoice=' . (int)$i['invoice_id'] . '&checkout=1">' . e(__('Pay')) . '</a>' : '<span class="muted">-</span>')
          . '</td></tr>';
}
if ($inv === '') $inv = '<tr><td colspan="5" class="muted">' . e(__('No invoice yet. The first one comes on the 1st of next month.')) . '</td></tr>';

render_page('Company packages', view('company.html', [
    'alerts'   => raw($alerts . (company_overdue($conn, $cid) ? alert_error(__('An invoice is overdue. New weeks can be booked once it is paid.'))->html : '')),
    'name'     => $company['name'],
    'csrf'     => csrf_field(),
    'courts'   => raw($courtOpts),
    'weeks'    => raw($weekOpts),
    'rows'     => raw($rows),
    'invoices' => raw($inv),
    'min_date' => date('Y-m-d'),
    'max_date' => (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d'),
    'f_date'   => valid_date($f['date']) ? $f['date'] : '',
    'f_start'  => valid_time($f['start']) ? clock(normalize_time($f['start'])) : '',
    'f_end'    => valid_time($f['end']) ? clock(normalize_time($f['end'])) : '',
    'terms'    => __('Each week is priced like any booking of that court and time. Call a week off for free up to :hours hours before; after that it stays on the invoice. The invoice for each month comes on the 1st of the next and is due in :days days.',
                     ['hours' => COMPANY_CANCEL_HOURS, 'days' => COMPANY_INVOICE_DAYS])
                . (COMPANY_DISCOUNT_PERCENT > 0 ? ' ' . __(':pct% off every invoice.', ['pct' => COMPANY_DISCOUNT_PERCENT]) : ''),
]));
