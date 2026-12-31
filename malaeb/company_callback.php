<?php
// company_callback.php — verify a company invoice's payment, then mark it
// paid. The payment is read back and checked against this invoice (amount and
// invoice reference), as in payment_callback.php.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$id  = (int)($_GET['invoice'] ?? $_POST['invoice'] ?? 0);
$inv = invoice_find($conn, $id, (int)$_SESSION['user_id']);
if (!$inv || $inv['status'] !== 'unpaid') {
    $inv ? flash('success', __('This invoice is already paid.')) : flash('error', __('Invoice not found.'));
    redirect('company.php');
}
if (PAYMENTS_MODE !== 'live') {
    csrf_check();
    $paymentId = 'sim_' . (input($_POST, 'outcome') === 'paid' ? 'paid' : 'failed') . '_invoice_' . $id;
} else {
    $paymentId = input($_GET, 'id');
}
$result = moyasar_verify_payment($paymentId, invoice_due_halalas($inv), (string)($inv['invoice_ref'] ?? ''));
if (!$result['paid']) {
    $suspicious = in_array($result['reason'], ['wrong_invoice', 'unbound_payment', 'amount_mismatch'], true);
    audit($suspicious ? 'payment.rejected_suspicious' : 'payment.failed', ['invoice' => $id, 'reason' => $result['reason']]);
    flash('error', __('Payment was not completed. You can try again from the Company page.'));
    redirect('company.php');
}
$u = $conn->prepare("UPDATE company_invoices SET status = 'paid', payment_id = ?, paid_at = NOW() WHERE invoice_id = ? AND status = 'unpaid'");
$u->bind_param("si", $result['id'], $id);
$u->execute();
audit('company.invoice_paid', ['invoice' => $id, 'payment' => $result['id'], 'amount' => invoice_due_halalas($inv)]);
flash('success', __('Invoice paid. Thank you!'));
redirect('company.php');
