<?php
// ============================================================
//  config/codes.php — how the 6-digit codes (sign-up, forgotten password)
//  go out: by email or by text message.
//
//    WAGTI_CODE_CHANNEL  email  (default) to the email given at sign-up.
//                               A stopgap until SMS can go live (that needs a
//                               commercial registration and a registered
//                               sender name). An email code proves the email
//                               address only, never the phone number.
//                        sms    the text-message path, as before
//                               (config/sms.php, includes/sms.php).
//
//    WAGTI_MAIL_MODE     simulate (default) no mail is sent: the code is
//                                 shown on the code screen, marked as a test,
//                                 and written to the PHP error log
//                        off      no code step at all
//
//  As with SMS, the simulated sender never runs on a production server: it
//  shows the code on the page that asks for it, so the step would prove
//  nothing. A real mail sender adds a 'live' mode in includes/mail.php;
//  until it exists 'live' is refused and treated as 'off', with a log line.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/sms.php';

$channel = getenv('WAGTI_CODE_CHANNEL') ?: 'email';
if (!in_array($channel, ['email', 'sms'], true)) {
    error_log("Wagti: WAGTI_CODE_CHANNEL={$channel} is not email or sms; codes go by email.");
    $channel = 'email';
}
define('CODE_CHANNEL', $channel);
define('MAIL_MODE', getenv('WAGTI_MAIL_MODE') ?: 'simulate');

$mailProblem = null;
if (!in_array(MAIL_MODE, ['simulate', 'off'], true)) {
    $mailProblem = 'WAGTI_MAIL_MODE=' . MAIL_MODE . ' has no sender behind it yet (use simulate or off)';
} elseif (MAIL_MODE === 'simulate' && getenv('MALAEB_ENV') === 'production') {
    $mailProblem = 'a real mail sender; the simulated one shows codes on screen and is never used in production';
}
define('EMAIL_CODES_ENABLED', MAIL_MODE === 'simulate' && $mailProblem === null);
if (CODE_CHANNEL === 'email' && $mailProblem !== null) {
    error_log("Wagti: codes by email are OFF. They need {$mailProblem}.");
}
unset($channel, $mailProblem);

// Is there a working sender for the chosen channel?
define('CODES_ENABLED', CODE_CHANNEL === 'email' ? EMAIL_CODES_ENABLED : PHONE_VERIFY_ENABLED);
// Is that sender the simulated one (the code is shown on screen)?
define('CODES_SIMULATED', CODE_CHANNEL === 'email' ? MAIL_MODE === 'simulate' : SMS_MODE === 'simulate');
