<?php
// ============================================================
//  config/sms.php — how verification codes reach the customer's phone.
//
//  Nothing secret is committed here, and no SMS provider is wired in yet.
//  On your machine the sender runs in SIMULATE mode: no message is sent,
//  the code is shown on the verification screen itself (marked as a test,
//  the same way the simulated Moyasar checkout is) and written to the PHP
//  error log, so the whole sign-up -> code -> account flow can be clicked
//  through without an SMS account.
//
//    WAGTI_SMS_MODE  simulate  (default) codes on screen, nothing sent
//                    off       no code step at all; sign-up works as before
//
//  A real provider adds a third mode, 'live', in includes/sms.php. Until it
//  exists, 'live' is refused and treated as 'off', with a log line.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

define('SMS_MODE', getenv('WAGTI_SMS_MODE') ?: 'simulate');

// On a real server the simulated sender must never run: it prints the code
// on the very page that asks for it, so the step would prove nothing while
// looking like it did. With no real sender to use, production skips the code
// step entirely (sign-up and login behave as they did before it existed) and
// the log says so each time sign-up or login runs, the same way payments
// report themselves switched off.
$smsProblem = null;
if (!in_array(SMS_MODE, ['simulate', 'off'], true)) {
    $smsProblem = 'WAGTI_SMS_MODE=' . SMS_MODE . ' has no sender behind it yet (use simulate or off)';
} elseif (SMS_MODE === 'simulate' && getenv('MALAEB_ENV') === 'production') {
    $smsProblem = 'a real SMS sender; the simulated one shows codes on screen and is never used in production';
}
define('PHONE_VERIFY_ENABLED', SMS_MODE === 'simulate' && $smsProblem === null);
if ($smsProblem !== null) {
    error_log("Wagti: phone verification is OFF. It needs {$smsProblem}.");
}
unset($smsProblem);
