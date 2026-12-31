<?php
// ============================================================
//  includes/password_reset.php — "forgot your password?".
//
//  forgot.php          email -> a 6-digit code texted to the account's phone,
//                      or emailed to that address (WAGTI_CODE_CHANNEL=email)
//  reset_code.php      the code, on the same animated screen as sign-up
//  reset_password.php  a new password; every other sign-in is then ended
//
//  The rule that shapes all of it: the screens must look exactly the same
//  whether or not the email has an account, so the reset cannot be used to
//  find out who is a customer. So the state the visitor sees (the resend
//  wait, the tries left, expiry) is kept in their session and moves the
//  same way for an email with no account. The database still decides
//  everything that matters for a real account: the code itself, its tries
//  (OTP_MAX_TRIES), its expiry and the hourly send limits (includes/otp.php).
//  When those disagree with the session (a limit stopped a text, say), the
//  visitor just sees "not a match", the same as for a stranger.
//
//  Admin accounts are not reset by code, by text or by email: whoever took
//  over the admin's phone number (a SIM swap) or mailbox would get the whole site. They get the
//  same neutral screens, and reset from the server (SERVER_SETUP.md).
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/throttle.php';

// After the right code, this long to choose the new password.
const RESET_CHOOSE_MINUTES = 10;

// Begin a reset for whatever email was typed. Never says whether it exists.
function reset_start(mysqli $conn, string $email): void {
    $email = throttle_key($email);
    $stmt  = $conn->prepare("SELECT user_id, phone, role FROM users WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    // By text the account needs a phone number; by email the address is the account's own.
    $eligible = $user && $user['role'] !== 'admin' && (CODE_CHANNEL === 'email' || trim((string)$user['phone']) !== '');

    // Fresh session id: from here the session carries a step of a reset.
    session_regenerate_id(true);
    unset($_SESSION['otp_sim_code'], $_SESSION['verify_user_id']);
    $_SESSION['reset'] = [
        'uid'         => $eligible ? (int)$user['user_id'] : 0,
        'sent_at'     => time(),
        'tries'       => OTP_MAX_TRIES,
        'verified_at' => null,
    ];

    if ($eligible) {
        $sent = otp_send($conn, (int)$user['user_id'], (string)$user['phone'], 'reset');
        audit('password_reset.requested', ['account' => (int)$user['user_id'], 'sent' => $sent['ok'], 'reason' => $sent['reason']]);
    } else {
        audit('password_reset.requested', ['account' => $user ? (int)$user['user_id'] : null,
                                           'email' => $email, 'sent' => false,
                                           'reason' => $user ? ($user['role'] === 'admin' ? 'admin_account' : 'no_phone') : 'no_account']);
    }
}

function reset_state(): ?array {
    $st = $_SESSION['reset'] ?? null;
    return is_array($st) ? $st : null;
}

// Seconds before another code may be asked for, as the visitor sees it.
function reset_wait(array $st, ?int $now = null): int {
    return max(0, OTP_RESEND_SECONDS - (($now ?? time()) - (int)$st['sent_at']));
}

// The visitor-facing decision, before any code is compared. Pure, so
// tests/reset_tests.php can walk it for an account and for a stranger.
// Returns null when the code should be checked, or the verdict otherwise.
function reset_precheck(array $st, string $entered, ?int $now = null): ?array {
    if (!otp_well_formed($entered)) return ['result' => 'malformed', 'tries_left' => (int)$st['tries']];
    if ((int)$st['tries'] <= 0)     return ['result' => 'spent', 'tries_left' => 0];
    if (($now ?? time()) - (int)$st['sent_at'] > OTP_TTL_MINUTES * 60) {
        return ['result' => 'expired', 'tries_left' => (int)$st['tries']];
    }
    return null;
}

// Check the code typed. Only a real account with its right, live reset code
// passes; everything else is a used-up try, the same for everyone.
function reset_check(mysqli $conn, string $entered): array {
    $st = reset_state();
    if (!$st) return ['result' => 'none', 'tries_left' => 0];
    $early = reset_precheck($st, $entered);
    if ($early) return $early;

    if ($st['uid'] > 0) {
        $verdict = otp_verify($conn, (int)$st['uid'], $entered, 'reset');
        audit('password_reset.code_' . $verdict['result'], ['account' => (int)$st['uid']]);
        if ($verdict['result'] === 'ok') {
            $_SESSION['reset']['verified_at'] = time();
            $_SESSION['reset']['channel'] = $verdict['channel'];     // what the code proved
            return ['result' => 'ok', 'tries_left' => (int)$st['tries']];
        }
    }
    $_SESSION['reset']['tries'] = max(0, (int)$st['tries'] - 1);
    return ['result' => 'wrong', 'tries_left' => $_SESSION['reset']['tries']];
}

// Ask for a new code. The answer depends only on the session's own wait.
function reset_resend(mysqli $conn): array {
    $st = reset_state();
    if (!$st) return ['ok' => false, 'wait' => 0, 'sim_code' => null];
    $wait = reset_wait($st);
    if ($wait > 0) return ['ok' => false, 'wait' => $wait, 'sim_code' => null];

    $sim = null;
    if ($st['uid'] > 0) {
        $stmt = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
        $stmt->bind_param("i", $st['uid']);
        $stmt->execute();
        $phone = (string)($stmt->get_result()->fetch_assoc()['phone'] ?? '');
        $sent  = otp_send($conn, (int)$st['uid'], $phone, 'reset');
        audit('password_reset.code_resend', ['account' => (int)$st['uid'], 'sent' => $sent['ok'], 'reason' => $sent['reason']]);
        if ($sent['ok']) $sim = $_SESSION['otp_sim_code'] ?? null;
    }
    $_SESSION['reset']['sent_at'] = time();
    $_SESSION['reset']['tries']   = OTP_MAX_TRIES;
    return ['ok' => true, 'wait' => OTP_RESEND_SECONDS, 'sim_code' => $sim];
}

// The account allowed to choose a new password now, or null.
function reset_verified_user(mysqli $conn): ?array {
    $st = reset_state();
    if (!$st || $st['uid'] <= 0 || !$st['verified_at']
        || time() - (int)$st['verified_at'] > RESET_CHOOSE_MINUTES * 60) {
        return null;
    }
    $stmt = $conn->prepare("SELECT user_id, full_name, email, role FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $st['uid']);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Store the new password, end every other sign-in, and sign this one in.
function reset_complete(mysqli $conn, array $user, string $newPassword): void {
    $hash = password_hash($newPassword, PASSWORD_DEFAULT, PASSWORD_OPTIONS);
    $uid  = (int)$user['user_id'];
    // session_epoch + 1 is what ends the other sessions (includes/auth.php).
    // The code also proved what it was sent to: the phone by text, the email
    // address by email (never the phone).
    $up = $conn->prepare(($_SESSION['reset']['channel'] ?? 'sms') === 'email'
        ? "UPDATE users SET password = ?, session_epoch = session_epoch + 1,
                            email_verified_at = COALESCE(email_verified_at, NOW())
           WHERE user_id = ?"
        : "UPDATE users SET password = ?, session_epoch = session_epoch + 1,
                            phone_verified_at = COALESCE(phone_verified_at, NOW())
           WHERE user_id = ?"
    );
    $up->bind_param("si", $hash, $uid);
    $up->execute();
    // Nothing left of this reset can be used again.
    $done = $conn->prepare("UPDATE phone_codes SET used_at = NOW() WHERE user_id = ? AND purpose = 'reset' AND used_at IS NULL");
    $done->bind_param("i", $uid);
    $done->execute();
    // Failed logins from before no longer mean anything.
    login_succeeded($conn, (string)$user['email']);

    unset($_SESSION['reset']);
    loginUser($user);
    audit('password_reset.completed', ['account' => $uid]);
}
