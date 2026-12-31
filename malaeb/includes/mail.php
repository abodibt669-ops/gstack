<?php
// ============================================================
//  includes/mail.php — the one place an email leaves the site.
//
//  Only the simulated sender exists today (see config/codes.php). It sends
//  nothing: it keeps the code in the session so the code screen can show it
//  in a clearly marked "test mode" note, and writes the message to the PHP
//  error log with the address masked.
//
//  A real sender replaces the body of mail_send() for a 'live' mode: one
//  authenticated request to a mail service (or SMTP), the key read from
//  getenv(), returning false on any failure so otp_send() can retire the code
//  nobody received. SERVER_SETUP.md lists what that needs.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// s•••@example.com: enough to recognise your own address, not to read
// someone else's off a screenshot.
function mail_mask(string $email): string {
    $at = strrpos($email, '@');
    if ($at === false || $at === 0) return '•••';
    return mb_substr($email, 0, 1) . '•••' . substr($email, $at);
}

// $code is passed separately only for the simulated sender, which has to put
// it on screen; a real sender sends $subject and $text and ignores it.
function mail_send(string $to, string $subject, string $text, string $code): bool {
    if (MAIL_MODE !== 'simulate' || !EMAIL_CODES_ENABLED || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $_SESSION['otp_sim_code'] = $code;
    $GLOBALS['wagti_mail_outbox'][] = ['to' => $to, 'subject' => $subject, 'text' => $text];   // read by the tests
    error_log('Wagti email (simulated, not sent) to ' . mail_mask($to) . ': ' . $subject . ' / ' . str_replace("\n", ' / ', $text));
    return true;
}
