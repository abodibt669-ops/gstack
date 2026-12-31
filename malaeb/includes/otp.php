<?php
// ============================================================
//  includes/otp.php — the one-time code that proves a new customer owns
//  the mobile number (or, with WAGTI_CODE_CHANNEL=email, the email address)
//  they signed up with. config/codes.php picks the channel; a code proves
//  only what it was sent to: an email code sets users.email_verified_at and
//  never phone_verified_at.
//
//  The flow:
//    register.php / login.php  a correct sign-up (or a correct password on
//                              an account whose number is not confirmed yet)
//                              does NOT log the customer in. otp_begin()
//                              parks the account id in the session as
//                              "waiting for a code" and sends one.
//    verify.php                checks what they type. Only a right code
//                              logs them in and marks the number confirmed.
//
//  Every decision is made here on the server. The screen only shows the
//  outcome: the browser never sees the code (except the simulated one, on a
//  development machine) and cannot mark itself verified.
//
//  Limits, all counted in the database so they survive a new session:
//    OTP_MAX_TRIES             wrong guesses per code; then a new code is needed
//    OTP_TTL_MINUTES           a code is dead after this long
//    OTP_RESEND_SECONDS        wait between two codes
//    OTP_SENDS_PER_HOUR_USER   codes per account per hour
//    OTP_SENDS_PER_HOUR_IP     codes per IP per hour, whatever the account:
//                              SMS costs money per message, and a bot signing
//                              up account after account would otherwise turn
//                              this page into someone's free (to them) SMS
//                              cannon
//
//  Nothing about this runs before migrations/002_phone_verification.sql: on
//  an older database the code step is skipped and the log says why, the
//  same way login throttling behaves without its table.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/../config/codes.php';    // loads config/sms.php too
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/mail.php';

const OTP_LENGTH              = 6;
const OTP_MAX_TRIES           = 3;
const OTP_TTL_MINUTES         = 10;
const OTP_RESEND_SECONDS      = 30;
const OTP_SENDS_PER_HOUR_USER = 5;
const OTP_SENDS_PER_HOUR_IP   = 20;

// ---------------------------------------------------------------
//  Pure helpers (no database). tests/otp_tests.php covers these.
// ---------------------------------------------------------------

// What the customer typed, as plain ASCII digits. Arabic keyboards on phones
// type ٠١٢٣٤٥٦٧٨٩ (and Persian ones ۰۱۲۳۴۵۶۷۸۹); both mean the same code,
// so they are folded to 0-9 before anything else looks at them. Spaces and
// dashes from a pasted "123 456" or "123-456" are dropped.
function otp_normalize(string $raw): string {
    $raw = strtr($raw, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ]);
    return preg_replace('/[\s\-]+/u', '', $raw);
}

function otp_well_formed(string $code): bool {
    return preg_match('/^[0-9]{' . OTP_LENGTH . '}$/', $code) === 1;
}

// random_int is the CSPRNG; mt_rand / rand would make the next code guessable.
function otp_new_code(): string {
    return str_pad((string)random_int(0, 10 ** OTP_LENGTH - 1), OTP_LENGTH, '0', STR_PAD_LEFT);
}

// Only this goes in the database, never the code itself. The user id is
// mixed in so two customers who happen to get the same code store different
// values. A six-digit code could be recovered from its hash by anyone holding
// a copy of the database, which is why the real protection is that a code is
// worth nothing after OTP_TTL_MINUTES and OTP_MAX_TRIES wrong guesses.
// The purpose is mixed in too, so a sign-up code can never pass for a
// password-reset code (or the reverse) even if the two ever met in one check.
function otp_hash(int $userId, string $code, string $purpose = 'signup'): string {
    return hash('sha256', $purpose . ':' . $userId . ':' . $code);
}

// What a code is for. Each kind lives separately: its own latest code, its
// own resend wait, and a new one retires only earlier codes of its kind.
// (The hourly send limits count every kind together: they are about texts
// sent, whatever for.)
const OTP_PURPOSES = ['signup', 'reset'];

// 0551112222 -> 05• ••• ••22. Enough for the customer to recognise their own
// number, not enough to read someone else's off a shoulder or a screenshot.
function otp_mask_phone(string $phone): string {
    $digits = preg_replace('/\D/', '', $phone);
    if (strlen($digits) < 6) return str_repeat('•', max(strlen($digits), 4));
    $masked = substr($digits, 0, 2) . str_repeat('•', strlen($digits) - 4) . substr($digits, -2);
    // Grouped the way Saudi mobiles are written: 05X XXX XXXX. Counted in
    // characters, not bytes: each • is three bytes of UTF-8.
    return mb_strlen($masked) === 10
        ? mb_substr($masked, 0, 3) . ' ' . mb_substr($masked, 3, 3) . ' ' . mb_substr($masked, 6)
        : $masked;
}

// The decision itself, over the customer's latest code row (or null).
// Returns ['result' => ..., 'tries_left' => n] where result is one of:
//   ok         right code, still alive
//   wrong      wrong code; tries_left says how many remain on this code
//   malformed  not six digits; not counted as a try (a slip, not a guess)
//   expired    the code is older than OTP_TTL_MINUTES
//   spent      OTP_MAX_TRIES wrong guesses already; a new code is needed
//   none       no code waiting (never sent, already used or replaced)
// Checked in that order on purpose: a dead code says it is dead even when
// the guess would have been right, so an expired code cannot be confirmed
// by guessing it.
function otp_judge(?array $row, string $entered): array {
    $left = $row ? max(0, OTP_MAX_TRIES - (int)$row['attempts']) : 0;
    if (!otp_well_formed($entered)) return ['result' => 'malformed', 'tries_left' => $left];
    if (!$row || $row['used_at'] !== null) return ['result' => 'none', 'tries_left' => 0];
    if ($left === 0)                       return ['result' => 'spent', 'tries_left' => 0];
    if ((int)$row['is_expired'] === 1)     return ['result' => 'expired', 'tries_left' => $left];
    if (hash_equals($row['code_hash'], otp_hash((int)$row['user_id'], $entered, $row['purpose'] ?? 'signup'))) {
        return ['result' => 'ok', 'tries_left' => $left];
    }
    return ['result' => 'wrong', 'tries_left' => $left - 1];
}

// Seconds until another code may be sent, from the latest row (or null).
function otp_resend_wait(?array $row): int {
    if (!$row) return 0;
    return max(0, OTP_RESEND_SECONDS - (int)$row['age']);
}

// ---------------------------------------------------------------
//  Database side.
// ---------------------------------------------------------------

// Which of the code step's columns the database has: 'base' (migrations 002
// and 004) and 'email' (migration 013).
function otp_columns(mysqli $conn): array {
    static $have = null;
    if ($have !== null) return $have;
    try {
        $row = $conn->query(
            "SELECT
               (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'phone_verified_at')
             + (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_codes' AND COLUMN_NAME = 'purpose') AS base,
               (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email_verified_at')
             + (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'phone_codes' AND COLUMN_NAME = 'channel') AS email"
        )->fetch_assoc();
        $have = ['base' => (int)$row['base'] === 2, 'email' => (int)$row['email'] === 2];
    } catch (mysqli_sql_exception $e) {
        $have = ['base' => false, 'email' => false];
    }
    return $have;
}

// True when the database has what the code step needs (see the migrations).
function otp_ready(mysqli $conn): bool {
    static $said = false;
    $have  = otp_columns($conn);
    $ready = $have['base'] && (CODE_CHANNEL !== 'email' || $have['email']);
    if (!$ready && !$said) {
        $said = true;
        error_log($have['base']
            ? 'Wagti: codes by email are off until migrations/013_email_codes.sql is run.'
            : 'Wagti: phone codes are off until migrations/002_phone_verification.sql and 004_password_reset.sql are run.');
    }
    return $ready;
}

// The switch every page asks: is the code step on for this request?
function otp_enabled(mysqli $conn): bool {
    return CODES_ENABLED && otp_ready($conn);
}

// Does this account still have to prove itself with a code? By SMS: its
// phone number. By email: its email address, unless the phone is already
// proven (accounts from before, or confirmed by text). Switching back to SMS
// later asks email-only accounts for a phone code at their next login.
function otp_needs_verification(mysqli $conn, int $userId): bool {
    if (!otp_enabled($conn)) return false;
    $stmt = $conn->prepare("SELECT phone_verified_at, " . otp_email_col() . " AS email_verified_at FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row !== null && otp_unconfirmed($row);
}

// The same decision over a users row (phone_verified_at, email_verified_at).
function otp_unconfirmed(array $row): bool {
    return CODE_CHANNEL === 'email'
        ? $row['phone_verified_at'] === null && ($row['email_verified_at'] ?? null) === null
        : $row['phone_verified_at'] === null;
}

// users.email_verified_at for a SELECT, or NULL before migration 013.
function otp_email_col(): string {
    global $conn;
    return ($conn instanceof mysqli && otp_columns($conn)['email']) ? 'email_verified_at' : 'NULL';
}

// phone_codes.channel for a SELECT, or 'sms' before migration 013.
function otp_channel_col(): string {
    global $conn;
    return ($conn instanceof mysqli && otp_columns($conn)['email']) ? 'channel' : "'sms'";
}

// The customer's most recent code, with its age worked out by the database
// so the clock that wrote created_at is the same one that reads it.
function otp_latest(mysqli $conn, int $userId, bool $forUpdate = false, string $purpose = 'signup'): ?array {
    $stmt = $conn->prepare(
        "SELECT code_id, user_id, purpose, " . otp_channel_col() . " AS channel, code_hash, attempts, used_at,
                expires_at <= NOW()                      AS is_expired,
                TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
         FROM phone_codes WHERE user_id = ? AND purpose = ?
         ORDER BY code_id DESC LIMIT 1" . ($forUpdate ? " FOR UPDATE" : "")
    );
    $stmt->bind_param("is", $userId, $purpose);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Send a fresh code, unless a limit says not yet.
// Returns ['ok' => bool, 'reason' => null|'cooldown'|'limit'|'send_failed', 'wait' => seconds].
function otp_send(mysqli $conn, int $userId, string $phone, string $purpose = 'signup'): array {
    if (!in_array($purpose, OTP_PURPOSES, true)) throw new InvalidArgumentException("unknown code purpose $purpose");
    $wait = otp_resend_wait(otp_latest($conn, $userId, false, $purpose));
    if ($wait > 0) return ['ok' => false, 'reason' => 'cooldown', 'wait' => $wait];

    $ip   = substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45);
    $stmt = $conn->prepare(
        "SELECT SUM(user_id = ?) AS by_user, SUM(ip = ?) AS by_ip
         FROM phone_codes
         WHERE created_at > NOW() - INTERVAL 1 HOUR AND (user_id = ? OR ip = ?)"
    );
    $stmt->bind_param("isis", $userId, $ip, $userId, $ip);
    $stmt->execute();
    $sent = $stmt->get_result()->fetch_assoc();
    if ((int)($sent['by_user'] ?? 0) >= OTP_SENDS_PER_HOUR_USER
        || (int)($sent['by_ip'] ?? 0) >= OTP_SENDS_PER_HOUR_IP) {
        return ['ok' => false, 'reason' => 'limit', 'wait' => 0];
    }

    // By email: to the address on the account, never one typed on the screen.
    $email = null;
    if (CODE_CHANNEL === 'email') {
        $e = $conn->prepare("SELECT email FROM users WHERE user_id = ?");
        $e->bind_param("i", $userId);
        $e->execute();
        $email = (string)($e->get_result()->fetch_assoc()['email'] ?? '');
    }

    $code = otp_new_code();
    $hash = otp_hash($userId, $code, $purpose);

    // One live code per customer and purpose: a new one retires whatever came
    // before, so an old code read off a lost phone stops working the moment it
    // is replaced.
    $old = $conn->prepare("UPDATE phone_codes SET used_at = NOW() WHERE user_id = ? AND purpose = ? AND used_at IS NULL");
    $old->bind_param("is", $userId, $purpose);
    $old->execute();

    $channel = CODE_CHANNEL;
    $ins = $conn->prepare($email !== null
        ? "INSERT INTO phone_codes (user_id, purpose, channel, phone, email, ip, code_hash, expires_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL " . OTP_TTL_MINUTES . " MINUTE)"
        : "INSERT INTO phone_codes (user_id, purpose, phone, ip, code_hash, expires_at)
           VALUES (?, ?, ?, ?, ?, NOW() + INTERVAL " . OTP_TTL_MINUTES . " MINUTE)");
    $email !== null
        ? $ins->bind_param("issssss", $userId, $purpose, $channel, $phone, $email, $ip, $hash)
        : $ins->bind_param("issss", $userId, $purpose, $phone, $ip, $hash);
    $ins->execute();
    $codeId = $ins->insert_id;

    // Rows only matter for an hour (the send limits) and a few minutes (the
    // code itself); a day of history is plenty for looking into abuse.
    $conn->query("DELETE FROM phone_codes WHERE created_at < NOW() - INTERVAL 1 DAY");

    $text = $purpose === 'reset'
        ? __('Your Wagti password reset code is :code. It expires in :minutes minutes. If you did not ask for it, ignore this message and never share the code.',
             ['code' => $code, 'minutes' => OTP_TTL_MINUTES])
        : __('Your Wagti code is :code. It expires in :minutes minutes. Never share it with anyone.',
             ['code' => $code, 'minutes' => OTP_TTL_MINUTES]);
    $delivered = $email !== null
        ? mail_send($email, otp_mail_subject($purpose), otp_mail_text($purpose, $code), $code)
        : sms_send($phone, $text, $code);
    if (!$delivered) {
        // Nobody received it, so nobody should be able to use it.
        $dead = $conn->prepare("UPDATE phone_codes SET used_at = NOW() WHERE code_id = ?");
        $dead->bind_param("i", $codeId);
        $dead->execute();
        return ['ok' => false, 'reason' => 'send_failed', 'wait' => 0];
    }
    return ['ok' => true, 'reason' => null, 'wait' => OTP_RESEND_SECONDS];
}

// Check what the customer typed. Locks their latest code row while it does,
// so two requests racing with guesses cannot both use the same last try.
// Only codes of the given purpose are looked at: a sign-up code typed into
// the reset screen is simply "no match", and the reverse.
function otp_verify(mysqli $conn, int $userId, string $entered, string $purpose = 'signup'): array {
    $conn->begin_transaction();
    try {
        $row     = otp_latest($conn, $userId, true, $purpose);
        $verdict = otp_judge($row, $entered);

        if ($verdict['result'] === 'wrong') {
            $up = $conn->prepare("UPDATE phone_codes SET attempts = attempts + 1 WHERE code_id = ?");
            $up->bind_param("i", $row['code_id']);
            $up->execute();
        } elseif ($verdict['result'] === 'ok') {
            $up = $conn->prepare("UPDATE phone_codes SET used_at = NOW() WHERE code_id = ?");
            $up->bind_param("i", $row['code_id']);
            $up->execute();
            // A code proves what it was sent to, and only that: an email code
            // says nothing about the phone number.
            $me = $conn->prepare(($row['channel'] ?? 'sms') === 'email'
                ? "UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE user_id = ?"
                : "UPDATE users SET phone_verified_at = COALESCE(phone_verified_at, NOW()) WHERE user_id = ?");
            $me->bind_param("i", $userId);
            $me->execute();
        }
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    return $verdict + ['channel' => $row['channel'] ?? 'sms'];
}

// The email with a code: subject, and the body in Arabic then English (the
// mail is read wherever, in whatever language the reader prefers).
function otp_mail_subject(string $purpose): string {
    return in_both_langs(fn() => $purpose === 'reset' ? __('Your Wagti password reset code') : __('Your Wagti code'), ' / ');
}

function otp_mail_text(string $purpose, string $code): string {
    $vars = ['code' => $code, 'minutes' => OTP_TTL_MINUTES];
    return in_both_langs(fn() => $purpose === 'reset'
        ? __('Your Wagti password reset code is :code. It expires in :minutes minutes. If you did not ask for it, ignore this email and never share the code.', $vars)
        : __('Your Wagti code is :code. It expires in :minutes minutes. Never share it with anyone.', $vars));
}

// Park a just-identified customer as "waiting for a code" and send one.
// They are NOT logged in: isLoggedIn() stays false, so every other page
// treats them as a visitor until verify.php lets them through.
function otp_begin(mysqli $conn, int $userId, string $phone): array {
    // A new session id here for the same reason loginUser() takes one: the
    // session now carries something an attacker would want to have planted.
    session_regenerate_id(true);
    unset($_SESSION['user_id'], $_SESSION['full_name'], $_SESSION['role'], $_SESSION['otp_sim_code']);
    $_SESSION['verify_user_id'] = $userId;
    return otp_send($conn, $userId, $phone);
}
