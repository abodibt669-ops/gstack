<?php
// ============================================================
//  includes/referrals.php — invite a friend.
//
//  Every player has an invite link (invite.php). A friend who signs up with
//  it is remembered as invited by them. When that friend has played their
//  first paid booking (paid through Wagti, confirmed, its time over), both
//  get REFERRAL_CREDIT_SAR off a booking, usable for REFERRAL_CREDIT_DAYS:
//  the same credit the site already takes off at the checkout
//  (booking_credits, includes/refunds.php), as a fixed amount, at most
//  REFERRAL_MAX_PERCENT of one booking. Paid for by REFERRAL_PAID_BY (Wagti by
//  default): the court is paid its full price.
//  Guards: once per friend; at most REFERRAL_MAX_FRIENDS friends per person;
//  not yourself; only a new account (the link is read at sign-up); only after
//  a booking that was paid and played, so book-and-cancel earns nothing.
//  Off until migrations/028_referrals.sql, or with REFERRAL_CREDIT_SAR = 0.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function referrals_ready(mysqli $conn): bool {
    return REFERRAL_CREDIT_SAR > 0 && schema_ready($conn, '028_referrals.sql', ['users.ref_code', 'users.referred_by', 'booking_credits.amount_halalas']);
}

// The user's invite code, made the first time it is asked for.
function ref_code_for(mysqli $conn, int $userId): string {
    $q = $conn->prepare("SELECT ref_code FROM users WHERE user_id = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    $code = (string)($q->get_result()->fetch_assoc()['ref_code'] ?? '');
    if ($code !== '') return $code;
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';           // no 0/O, 1/I
    for ($try = 0; $try < 5; $try++) {
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= $abc[random_int(0, strlen($abc) - 1)];
        $u = $conn->prepare("UPDATE users SET ref_code = ? WHERE user_id = ? AND ref_code IS NULL");
        $u->bind_param("si", $code, $userId);
        try {
            $u->execute();
            if ($u->affected_rows) return $code;
            return ref_code_for($conn, $userId);          // set meanwhile
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;          // the same code twice: try another
        }
    }
    throw new RuntimeException('Could not make an invite code.');
}

function referral_link(string $code): string {
    return payment_url_to('register.php', ['ref' => $code]);
}

// The sign-up page was opened with ?ref=CODE: kept until the account is made.
function referral_remember(string $code): void {
    if (preg_match('/^[A-Z0-9]{8}$/', $code)) $_SESSION['ref_code'] = $code;
}

// A new account: who invited it (if anyone, and they still can invite).
function referral_attach(mysqli $conn, int $newUserId): void {
    $code = (string)($_SESSION['ref_code'] ?? '');
    unset($_SESSION['ref_code']);
    if (!referrals_ready($conn) || $code === '') return;
    $q = $conn->prepare("SELECT user_id FROM users WHERE ref_code = ? AND user_id <> ?");
    $q->bind_param("si", $code, $newUserId);
    $q->execute();
    $by = (int)($q->get_result()->fetch_assoc()['user_id'] ?? 0);
    if (!$by) return;
    $u = $conn->prepare("UPDATE users SET referred_by = ? WHERE user_id = ? AND referred_by IS NULL");
    $u->bind_param("ii", $by, $newUserId);
    $u->execute();
    audit('referral.signed_up', ['by' => $by, 'friend' => $newUserId]);
}

// Friends whose first paid booking has been played: credit both. Returns
// how many friends earned it. Run by the timed jobs and My Bookings.
function referrals_settle(mysqli $conn): int {
    if (!referrals_ready($conn) || !refunds_ready($conn)) return 0;
    $skip = "'" . implode("', '", NOT_PAID_HERE) . "'";       // our own fixed words
    $q = $conn->query("SELECT u.user_id, u.referred_by, u.phone,
                              (SELECT MIN(b.booking_id) FROM bookings b
                                WHERE b.user_id = u.user_id AND b.status = 'confirmed' AND b.payment_id IS NOT NULL AND b.payment_id NOT IN ({$skip})
                                  AND TIMESTAMP(b.booking_date, b.end_time) < NOW()) AS first_booking
                       FROM users u WHERE u.referred_by IS NOT NULL AND u.referral_done_at IS NULL LIMIT 200");
    $done = 0;
    foreach ($q->fetch_all(MYSQLI_ASSOC) as $f) {
        if (!$f['first_booking']) continue;
        $friend = (int)$f['user_id']; $by = (int)$f['referred_by']; $bid = (int)$f['first_booking'];
        $m = $conn->prepare("UPDATE users SET referral_done_at = NOW() WHERE user_id = ? AND referral_done_at IS NULL");
        $m->bind_param("i", $friend);
        $m->execute();
        if (!$m->affected_rows) continue;               // another run got there first
        $amount = REFERRAL_CREDIT_SAR * 100; $paidBy = REFERRAL_PAID_BY;
        $ins = $conn->prepare("INSERT IGNORE INTO booking_credits (user_id, kind, percent, amount_halalas, paid_by, source_booking_id) VALUES (?, 'referral', 0, ?, ?, ?)");
        $ins->bind_param("iisi", $friend, $amount, $paidBy, $bid);
        $ins->execute();
        $vars = ['sar' => REFERRAL_CREDIT_SAR, 'days' => REFERRAL_CREDIT_DAYS];
        $q2 = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
        sms_notify((string)$f['phone'], in_both_langs(fn() => __('Wagti: thanks for playing! You and the friend who invited you each get :sar SAR off a booking, for :days days.', $vars)));
        // The one who invited: up to REFERRAL_MAX_FRIENDS friends.
        if (referral_friends_credited($conn, $by) < REFERRAL_MAX_FRIENDS) {
            $ins->bind_param("iisi", $by, $amount, $paidBy, $bid);
            $ins->execute();
            $q2->bind_param("i", $by);
            $q2->execute();
            sms_notify((string)($q2->get_result()->fetch_assoc()['phone'] ?? ''), in_both_langs(fn() => __('Wagti: a friend you invited played their first game. You get :sar SAR off a booking, for :days days.', $vars)));
        }
        audit('referral.credited', ['by' => $by, 'friend' => $friend, 'booking' => $bid, 'amount' => $amount, 'paid_by' => $paidBy]);
        $done++;
    }
    return $done;
}

// Referral credits this user was given as the one who invited.
function referral_friends_credited(mysqli $conn, int $userId): int {
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM booking_credits c JOIN bookings b ON b.booking_id = c.source_booking_id
                         WHERE c.user_id = ? AND c.kind = 'referral' AND b.user_id <> ?");
    $q->bind_param("ii", $userId, $userId);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'];
}

// [friends who signed up with the link, of them credited].
function referral_stats(mysqli $conn, int $userId): array {
    $q = $conn->prepare("SELECT COUNT(*) AS n, SUM(referral_done_at IS NOT NULL) AS done FROM users WHERE referred_by = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    $r = $q->get_result()->fetch_assoc();
    return [(int)$r['n'], (int)$r['done']];
}

// Halalas of referral credit not used yet and still valid.
function referral_credit_waiting(mysqli $conn, int $userId): int {
    $d = REFERRAL_CREDIT_DAYS;
    $q = $conn->prepare("SELECT COALESCE(SUM(amount_halalas), 0) AS n FROM booking_credits
                         WHERE user_id = ? AND kind = 'referral' AND used_at IS NULL AND created_at > NOW() - INTERVAL ? DAY");
    $q->bind_param("ii", $userId, $d);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'];
}

function referral_credits_count(mysqli $conn, int $userId): int {
    $d = REFERRAL_CREDIT_DAYS;
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM booking_credits WHERE user_id = ? AND kind = 'referral' AND used_at IS NULL AND created_at > NOW() - INTERVAL ? DAY");
    $q->bind_param("ii", $userId, $d);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'];
}
