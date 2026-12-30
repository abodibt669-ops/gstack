<?php
// ============================================================
//  includes/sms.php — the one place a text message leaves the site.
//
//  Only the simulated sender exists today (see config/sms.php). It sends
//  nothing: it keeps the code in the session so verify.php can show it in
//  a clearly marked "test mode" note, and writes it to the PHP error log.
//
//  A real provider (Unifonic, Taqnyat, Twilio, ...) replaces the body of
//  sms_send() for a 'live' mode: one authenticated HTTPS request with the
//  key read from getenv(), returning false on any failure so otp_send()
//  can retire the code nobody received. Saudi senders also need the sender
//  name registered with CST before messages are delivered.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// $code is passed separately only for the simulated sender, which has to
// put it on screen; a real sender sends $text and ignores it.
function sms_send(string $phone, string $text, string $code): bool {
    // PHONE_VERIFY_ENABLED is false for simulate on a production server, and
    // this has to refuse there too: a code put on screen in production would
    // let anyone confirm any number.
    if (SMS_MODE !== 'simulate' || !PHONE_VERIFY_ENABLED) {
        return false;
    }
    $_SESSION['otp_sim_code'] = $code;
    error_log('Wagti SMS (simulated, not sent) to ' . otp_mask_phone($phone) . ': ' . $text);
    return true;
}
