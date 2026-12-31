<?php
// company_pay.php — pay a company's monthly invoice (includes/companies.php).
// The same two modes as pay.php: a Moyasar invoice, or the local test
// checkout. Nothing is charged without the customer going through it.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$id  = (int)($_GET['invoice'] ?? 0);
$inv = invoice_find($conn, $id, (int)$_SESSION['user_id']);
if (!$inv || $inv['status'] !== 'unpaid') {
    $inv ? flash('success', __('This invoice is already paid.')) : flash('error', __('Invoice not found.'));
    redirect('company.php');
}
if (!PAYMENTS_AVAILABLE) {
    flash('error', __('Online payment is temporarily unavailable. Please try again later.'));
    redirect('company.php');
}
$amount = invoice_due_halalas($inv);
$description = __('Company invoice') . ' — ' . $inv['company'] . ' — ' . ltr_isolate($inv['month']) . ' (' . __(':count weeks', ['count' => (int)$inv['weeks']]) . ')';

if (PAYMENTS_MODE !== 'live' && !empty($_GET['checkout'])) {
    render_page('Checkout', view('pay.html', [
        'desc' => $description, 'amount' => halalas_label($amount),
        'action' => 'company_callback.php?invoice=' . $id, 'ref_name' => 'invoice', 'ref_id' => $id,
        'policy' => '', 'csrf' => csrf_field(),
    ]));
    return;
}
$res = moyasar_create_invoice($amount, $description, payment_url_to('company_callback.php', ['invoice' => $id]),
                              $id, 'company_pay.php?invoice=' . $id . '&checkout=1', 'invoice_' . $id);
if (!$res['ok']) {
    flash('error', __('Could not start payment right now. Please try again.'));
    redirect('company.php');
}
$up = $conn->prepare("UPDATE company_invoices SET invoice_ref = ? WHERE invoice_id = ? AND status = 'unpaid'");
$up->bind_param("si", $res['id'], $id);
$up->execute();
redirect($res['url']);
