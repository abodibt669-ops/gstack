<?php
// ============================================================
//  includes/companies.php — company packages.
//
//  A company books a court every week for its staff and pays one invoice a
//  month. Built on the fixed weekly booking (includes/series.php):
//    - someone signs up their company on company.php (name, commercial
//      registration number, a mobile); the admin approves it on
//      admin/approvals.php before it can book;
//    - an approved company books a court, day and time for 2 to
//      COMPANY_MAX_WEEKS weeks. Every free week is confirmed at once with
//      payment_id 'invoice' (taken weeks are skipped and named), all in one
//      booking_series marked with the company;
//    - on the 1st of each month the past month's weeks become one invoice
//      (less COMPANY_DISCOUNT_PERCENT, 0 by default, paid for by
//      COMPANY_DISCOUNT_PAID_BY), due in COMPANY_INVOICE_DAYS days, paid at a
//      normal checkout (company_pay.php). Nothing charges a saved card;
//    - a week can be called off for free up to COMPANY_CANCEL_HOURS before;
//      after that it stays on the invoice. A week the court calls off is not
//      on the invoice. With an invoice overdue, no new bookings until paid.
//  Every rule of a booking applies to each week: opening hours, closed hours,
//  no double booking, prices by time of day.
//  Off until migrations/026_companies.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function companies_ready(mysqli $conn): bool {
    return schema_ready($conn, '026_companies.sql', ['companies', 'company_invoices', 'bookings.company_id', 'booking_series.company_id']);
}

const COMPANY_STATUSES = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Not approved', 'suspended' => 'Suspended'];

function company_of_user(mysqli $conn, int $userId): ?array {
    if (!companies_ready($conn)) return null;
    $q = $conn->prepare("SELECT * FROM companies WHERE user_id = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

// Sign a company up (again, after a rejection). '' or why not.
function company_apply(mysqli $conn, int $userId, array $f): string {
    $name = trim($f['name'] ?? ''); $cr = trim($f['cr'] ?? ''); $phone = trim($f['phone'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) return __('Please enter the company\'s name (2 to 120 letters).');
    if (!preg_match('/^\d{10}$/', $cr)) return __('The commercial registration number has 10 digits.');
    if (!valid_phone($phone)) return __('Phone number must look like 05XXXXXXXX.');
    $have = company_of_user($conn, $userId);
    if ($have && $have['status'] !== 'rejected') return __('This account already has a company.');
    $q = $conn->prepare("INSERT INTO companies (user_id, name, cr_number, contact_phone) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE name = VALUES(name), cr_number = VALUES(cr_number), contact_phone = VALUES(contact_phone),
                                                 status = 'pending', reviewed_by = NULL, reviewed_at = NULL");
    $q->bind_param("isss", $userId, $name, $cr, $phone);
    $q->execute();
    audit('company.applied', ['user' => $userId]);
    return '';
}

// The admin's decision: approved, rejected, suspended (or approved again).
function company_review(mysqli $conn, int $companyId, int $adminId, string $status): bool {
    if (!in_array($status, ['approved', 'rejected', 'suspended'], true)) return false;
    $q = $conn->prepare("UPDATE companies SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE company_id = ?");
    $q->bind_param("sii", $status, $adminId, $companyId);
    $q->execute();
    if (!$q->affected_rows) return false;
    audit('company.' . $status, ['company' => $companyId]);
    $c = $conn->prepare("SELECT name, contact_phone FROM companies WHERE company_id = ?");
    $c->bind_param("i", $companyId);
    $c->execute();
    $row = $c->get_result()->fetch_assoc();
    if ($status === 'approved') sms_notify((string)$row['contact_phone'], in_both_langs(fn() => __('Wagti: :name is approved. You can book weekly courts for your staff on the Company page.', ['name' => $row['name']])));
    return true;
}

// An invoice past its due date and not paid?
function company_overdue(mysqli $conn, int $companyId): bool {
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM company_invoices WHERE company_id = ? AND status = 'unpaid' AND due_date < CURDATE()");
    $q->bind_param("i", $companyId);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'] > 0;
}

// Book a court every week. Returns ['series' => id, 'booked' => [dates],
// 'skipped' => [dates]] or an error message.
function company_book(mysqli $conn, array $company, array $court, string $date, string $start, string $end, int $weeks): array|string {
    if ($company['status'] !== 'approved') return __('Your company is not approved for booking yet.');
    if (company_overdue($conn, (int)$company['company_id'])) return __('An invoice is overdue. Pay it first, then book again.');
    if ($weeks < 2 || $weeks > COMPANY_MAX_WEEKS) return __('Choose between 2 and :max weeks.', ['max' => COMPANY_MAX_WEEKS]);
    if (($err = validate_slot($date, $start, $end)) !== '') return $err;
    $start = normalize_time($start); $end = slot_end($start, $end);
    $courtId = (int)$court['court_id'];
    $last = (new DateTimeImmutable($date))->modify('+' . ($weeks - 1) . ' weeks')->format('Y-m-d');
    $dates = series_dates($date, $weeks, $last);
    $uid = (int)$company['user_id']; $cid = (int)$company['company_id'];
    $conn->begin_transaction();
    try {
        $free = []; $busy = [];
        foreach ($dates as $d) {
            $clash = slot_clash($conn, $courtId, $d, $start, $end, ['lock' => true]);
            // Outside the hours on the first week: say so. A later week that
            // is (Eid closed, say) is skipped like a taken one.
            if ($clash === 'hours' && $d === $dates[0]) { $conn->rollback(); return hours_message(court_week($conn, $courtId), $d); }
            $clash === '' ? $free[] = $d : $busy[] = $d;
        }
        if (count($free) < 2) {
            $conn->rollback();
            return __('Fewer than two of those weeks are free, so there is no weekly booking to make. Pick another time.');
        }
        $prices = [];
        foreach ($free as $d) $prices[$d] = slot_price($conn, $court, $d, $start, $end);
        $sum = array_sum($prices); $n = count($free);
        $s = $conn->prepare("INSERT INTO booking_series (user_id, company_id, court_id, start_time, end_time, first_date, weeks, total_price, status, payment_id)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', 'invoice')");
        $s->bind_param("iiisssid", $uid, $cid, $courtId, $start, $end, $free[0], $n, $sum);
        $s->execute();
        $sid = (int)$conn->insert_id;
        $b = $conn->prepare("INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status, payment_id, series_id, company_id)
                             VALUES (?, ?, ?, ?, ?, ?, 'confirmed', 'invoice', ?, ?)");
        foreach ($prices as $d => $p) {
            $b->bind_param("iisssdii", $uid, $courtId, $d, $start, $end, $p, $sid, $cid);
            $b->execute();
        }
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    audit('company.series_booked', ['company' => $cid, 'series' => $sid, 'court' => $courtId, 'weeks' => $n, 'skipped' => count($busy), 'total' => $sum]);
    return ['series' => $sid, 'booked' => $free, 'skipped' => $busy];
}

// The company's weeks to come.
function company_upcoming(mysqli $conn, int $companyId): array {
    $q = $conn->prepare("SELECT b.booking_id, b.series_id, b.booking_date, b.start_time, b.end_time, b.total_price, c.name AS court, c.sport_type
                         FROM bookings b JOIN courts c ON c.court_id = b.court_id
                         WHERE b.company_id = ? AND b.status = 'confirmed' AND TIMESTAMP(b.booking_date, b.end_time) > NOW()
                         ORDER BY b.booking_date, b.start_time LIMIT 100");
    $q->bind_param("i", $companyId);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Can this week still be called off for free?
function company_can_cancel(string $date, string $start, ?DateTimeImmutable $now = null): bool {
    return slot_at($date, $start) >= ($now ?? new DateTimeImmutable())->modify('+' . COMPANY_CANCEL_HOURS . ' hours');
}

// Call off one week, or every week to come of its series ($all). Returns how
// many weeks were cancelled. Weeks too close stay booked (and on the invoice).
function company_cancel(mysqli $conn, int $companyId, int $bookingId, bool $all = false): int {
    $q = $conn->prepare("SELECT booking_id, series_id, court_id, booking_date, start_time FROM bookings WHERE booking_id = ? AND company_id = ? AND status = 'confirmed'");
    $q->bind_param("ii", $bookingId, $companyId);
    $q->execute();
    $b = $q->get_result()->fetch_assoc();
    if (!$b) return 0;
    $rows = [$b];
    if ($all && $b['series_id']) {
        $r = $conn->prepare("SELECT booking_id, series_id, court_id, booking_date, start_time FROM bookings WHERE series_id = ? AND company_id = ? AND status = 'confirmed'");
        $r->bind_param("ii", $b['series_id'], $companyId);
        $r->execute();
        $rows = $r->get_result()->fetch_all(MYSQLI_ASSOC);
    }
    $n = 0;
    $u = $conn->prepare("UPDATE bookings SET status = 'cancelled', cancel_reason = 'customer', cancelled_at = NOW() WHERE booking_id = ? AND status = 'confirmed'");
    foreach ($rows as $w) {
        if (!company_can_cancel($w['booking_date'], $w['start_time'])) continue;
        $u->bind_param("i", $w['booking_id']);
        $u->execute();
        $n += $u->affected_rows;
        if (groups_ready($conn)) waitlist_sweep($conn, (int)$w['court_id'], $w['booking_date']);
    }
    if ($n) audit('company.weeks_cancelled', ['company' => $companyId, 'booking' => $bookingId, 'weeks' => $n]);
    return $n;
}

// Make the invoices due: every month before this one with weeks not yet
// invoiced. Returns how many invoices were made.
function companies_invoice(mysqli $conn, ?DateTimeImmutable $now = null): int {
    if (!companies_ready($conn)) return 0;
    $now ??= new DateTimeImmutable();
    $first = $now->format('Y-m-01');
    $q = $conn->prepare("SELECT b.company_id, DATE_FORMAT(b.booking_date, '%Y-%m') AS month, COUNT(*) AS weeks, SUM(b.total_price) AS amount
                         FROM bookings b
                         WHERE b.company_id IS NOT NULL AND b.payment_id = 'invoice' AND b.status = 'confirmed' AND b.booking_date < ?
                           AND NOT EXISTS (SELECT 1 FROM company_invoices i WHERE i.company_id = b.company_id AND i.month = DATE_FORMAT(b.booking_date, '%Y-%m'))
                         GROUP BY b.company_id, month");
    $q->bind_param("s", $first);
    $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);     // read all before the next statement
    $due = $now->modify('+' . COMPANY_INVOICE_DAYS . ' days')->format('Y-m-d');
    $ins = $conn->prepare("INSERT IGNORE INTO company_invoices (company_id, month, weeks, amount, discount, due_date) VALUES (?, ?, ?, ?, ?, ?)");
    $made = 0;
    foreach ($rows as $r) {
        $amount = round((float)$r['amount'], 2);
        $disc = round($amount * COMPANY_DISCOUNT_PERCENT / 100, 2);
        $ins->bind_param("isidds", $r['company_id'], $r['month'], $r['weeks'], $amount, $disc, $due);
        $ins->execute();
        if (!$ins->affected_rows) continue;
        $made++;
        audit('company.invoiced', ['company' => (int)$r['company_id'], 'month' => $r['month'], 'amount' => $amount, 'discount' => $disc]);
        $c = $conn->prepare("SELECT contact_phone FROM companies WHERE company_id = ?");
        $c->bind_param("i", $r['company_id']);
        $c->execute();
        $vars = ['month' => $r['month'], 'sar' => number_format($amount - $disc, 2), 'date' => $due];
        sms_notify((string)($c->get_result()->fetch_assoc()['contact_phone'] ?? ''),
                   in_both_langs(fn() => __('Wagti: your invoice for :month is :sar SAR, due by :date. Pay it on the Company page.', $vars)));
    }
    return $made;
}

function company_invoices(mysqli $conn, int $companyId): array {
    $q = $conn->prepare("SELECT * FROM company_invoices WHERE company_id = ? ORDER BY month DESC");
    $q->bind_param("i", $companyId);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}

// An invoice of the company this user manages.
function invoice_find(mysqli $conn, int $invoiceId, int $userId): ?array {
    if (!companies_ready($conn)) return null;
    $q = $conn->prepare("SELECT i.*, c.name AS company FROM company_invoices i JOIN companies c ON c.company_id = i.company_id WHERE i.invoice_id = ? AND c.user_id = ?");
    $q->bind_param("ii", $invoiceId, $userId);
    $q->execute();
    return $q->get_result()->fetch_assoc() ?: null;
}

function invoice_due_halalas(array $inv): int {
    return payment_amount_halalas($inv['amount']) - payment_amount_halalas($inv['discount']);
}

// The admin's list: companies waiting first.
function companies_all(mysqli $conn): array {
    if (!companies_ready($conn)) return [];
    return $conn->query("SELECT c.*, u.full_name, u.email,
                                (SELECT COUNT(*) FROM company_invoices i WHERE i.company_id = c.company_id AND i.status = 'unpaid') AS unpaid
                         FROM companies c JOIN users u ON u.user_id = c.user_id
                         ORDER BY c.status = 'pending' DESC, c.created_at DESC")->fetch_all(MYSQLI_ASSOC);
}
