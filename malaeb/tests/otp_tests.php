<?php
// ============================================================
//  otp_tests.php — the phone code step's decisions.
//
//  Run it from the malaeb folder:   php tests/otp_tests.php
//
//  No database or SMS account needed: whether a code is right, dead or out
//  of tries is a pure function over the stored row (otp_judge), and whether
//  the step runs at all is decided by config/sms.php from the environment,
//  which each case below sets up in a fresh PHP process.
// ============================================================

define('MALAEB', true);
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/otp.php';

$passed = 0;
$failed = 0;
function check(string $what, $expected, $actual): void {
    global $passed, $failed;
    if ($expected === $actual) { $passed++; echo "  ok   {$what}\n"; return; }
    $failed++;
    echo "  FAIL {$what}\n";
    echo "         expected: " . var_export($expected, true) . "\n";
    echo "         actual:   " . var_export($actual, true) . "\n";
}

// A stored code row as otp_latest() returns it: user 7, code 482913, fresh.
function code_row(array $overrides = []): array {
    return array_merge([
        'code_id'    => 1,
        'user_id'    => 7,
        'code_hash'  => otp_hash(7, '482913'),
        'attempts'   => 0,
        'used_at'    => null,
        'is_expired' => 0,
        'age'        => 5,
    ], $overrides);
}

// ---------------------------------------------------------------
echo "\nWhat the customer types\n";
// ---------------------------------------------------------------
check('Arabic-Indic digits from an Arabic keyboard count as the same code',
    '482913', otp_normalize('٤٨٢٩١٣'));
check('Persian digits too', '482913', otp_normalize('۴۸۲۹۱۳'));
check('a pasted "482 913" or "482-913" loses its separator',
    ['482913', '482913'], [otp_normalize('482 913'), otp_normalize('482-913')]);
check('exactly six digits is a code; five, seven or a letter is not',
    [true, false, false, false],
    [otp_well_formed('482913'), otp_well_formed('48291'), otp_well_formed('4829130'), otp_well_formed('48291a')]);

$codes = [];
for ($i = 0; $i < 300; $i++) $codes[] = otp_new_code();
check('new codes are always six digits, leading zeros kept',
    true, count(array_filter($codes, 'otp_well_formed')) === 300);
check('new codes are not repeating (random_int, not a counter or a fixed test code)',
    true, count(array_unique($codes)) > 290);

check('the stored hash depends on the account, so equal codes store differently',
    true, otp_hash(7, '482913') !== otp_hash(8, '482913'));
check('the code itself is not what gets stored', false, str_contains(otp_hash(7, '482913'), '482913'));

check('the phone is masked like a Saudi number, only the ends showing',
    '05• ••• ••22', otp_mask_phone('0551112222'));

// ---------------------------------------------------------------
echo "\nChecking a code\n";
// ---------------------------------------------------------------
check('the right code passes', 'ok', otp_judge(code_row(), '482913')['result']);
check('a wrong code fails and uses up one of three tries',
    ['result' => 'wrong', 'tries_left' => 2], otp_judge(code_row(), '000000'));
check('the last wrong try leaves none',
    ['result' => 'wrong', 'tries_left' => 0], otp_judge(code_row(['attempts' => 2]), '000000'));
check('after three wrong tries even the right code is refused',
    'spent', otp_judge(code_row(['attempts' => 3]), '482913')['result']);
check('an expired code is refused even when the guess is right',
    'expired', otp_judge(code_row(['is_expired' => 1]), '482913')['result']);
check('a used or replaced code is refused', 'none', otp_judge(code_row(['used_at' => '2026-12-30 10:00:00']), '482913')['result']);
check('no code at all is refused', 'none', otp_judge(null, '482913')['result']);
check("another account's code does not work for this one",
    'wrong', otp_judge(code_row(['user_id' => 8]), '482913')['result']);
check('a sign-up code does not work as a password-reset code',
    'wrong', otp_judge(code_row(['purpose' => 'reset']), '482913')['result']);
check('and a reset code does not work as a sign-up code',
    'wrong', otp_judge(code_row(['code_hash' => otp_hash(7, '482913', 'reset')]), '482913')['result']);
check('a reset code checked as a reset code passes',
    'ok', otp_judge(code_row(['purpose' => 'reset', 'code_hash' => otp_hash(7, '482913', 'reset')]), '482913')['result']);
check('five digits is a slip, not a guess: no try is used up',
    ['result' => 'malformed', 'tries_left' => 3], otp_judge(code_row(), '48291'));

check('resending waits 30 seconds after the last code', [0, 25, 0],
    [otp_resend_wait(null), otp_resend_wait(code_row(['age' => 5])), otp_resend_wait(code_row(['age' => 45]))]);

// ---------------------------------------------------------------
echo "\nWhen the code step runs (config/sms.php)\n";
// ---------------------------------------------------------------
// Each case in a fresh process with a clean environment, returning whether
// the step is on, what the simulated sender did, and what was logged.
function sms_with(array $env): array {
    $code = 'define("MALAEB",1);'
          . 'require "' . dirname(__DIR__) . '/includes/i18n.php";'
          . 'require "' . dirname(__DIR__) . '/includes/otp.php";'
          . '$sent = sms_send("0551112222", "Your Wagti code is 482913.", "482913");'
          . 'echo "\nJSON:" . json_encode(["on" => PHONE_VERIFY_ENABLED, "sent" => $sent,'
          . ' "shown" => $_SESSION["otp_sim_code"] ?? null]);';
    $prefix = '';
    foreach ($env as $k => $v) $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    $out = (string) shell_exec('env -u MALAEB_ENV -u WAGTI_SMS_MODE ' . $prefix
                             . 'php -r ' . escapeshellarg($code) . ' 2>&1');
    $r = json_decode(substr($out, (int) strrpos($out, 'JSON:') + 5), true) ?: [];
    $r['logged_off']  = str_contains($out, 'phone verification is OFF');
    $r['logged_code'] = str_contains($out, '482913.');
    $r['logged_full_number'] = str_contains($out, '0551112222');
    return $r;
}

$dev = sms_with([]);
check('on your own machine the step is on, with the simulated sender', true, $dev['on'] ?? null);
check('the simulated code is kept for the screen to show', '482913', $dev['shown'] ?? null);
check('and logged for the developer, without the full phone number',
    [true, false], [$dev['logged_code'], $dev['logged_full_number']]);

$prod = sms_with(['MALAEB_ENV' => 'production']);
check('in production the simulated sender is never used: no step, nothing shown, and the log says so',
    [false, false, null, true], [$prod['on'] ?? null, $prod['sent'] ?? null, $prod['shown'] ?? null, $prod['logged_off']]);

$off = sms_with(['WAGTI_SMS_MODE' => 'off']);
check('WAGTI_SMS_MODE=off turns the step off quietly', [false, false], [$off['on'] ?? null, $off['logged_off']]);

$typo = sms_with(['WAGTI_SMS_MODE' => 'live']);
check('a mode with no sender behind it (live, a typo) is off and logged, not half-working',
    [false, false, true], [$typo['on'] ?? null, $typo['sent'] ?? null, $typo['logged_off']]);

// ---------------------------------------------------------------
echo "\nCodes by email (config/codes.php, includes/mail.php)\n";
// ---------------------------------------------------------------
function mail_with(array $env): array {
    $code = 'define("MALAEB",1);'
          . 'require "' . dirname(__DIR__) . '/includes/i18n.php";'
          . 'require "' . dirname(__DIR__) . '/includes/otp.php";'
          . '$sent = mail_send("saud@example.com", "Your Wagti code", "Your Wagti code is 482913.", "482913");'
          . '$row = fn($p, $e) => ["phone_verified_at" => $p, "email_verified_at" => $e];'
          . 'echo "\nJSON:" . json_encode(["channel" => CODE_CHANNEL, "on" => CODES_ENABLED, "sim" => CODES_SIMULATED, "sent" => $sent,'
          . ' "shown" => $_SESSION["otp_sim_code"] ?? null, "outbox" => count($GLOBALS["wagti_mail_outbox"] ?? []),'
          . ' "needs" => [otp_unconfirmed($row(null, null)), otp_unconfirmed($row(null, "2027-01-01")), otp_unconfirmed($row("2027-01-01", null))]]);';
    $prefix = '';
    foreach ($env as $k => $v) $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    $out = (string) shell_exec('env -u MALAEB_ENV -u WAGTI_SMS_MODE -u WAGTI_MAIL_MODE -u WAGTI_CODE_CHANNEL ' . $prefix
                             . 'php -r ' . escapeshellarg($code) . ' 2>&1');
    $r = json_decode(substr($out, (int) strrpos($out, 'JSON:') + 5), true) ?: [];
    $r['logged_off']   = str_contains($out, 'codes by email are OFF');
    $r['logged_code']  = str_contains($out, '482913.');
    $r['logged_email'] = str_contains($out, 'saud@example.com');
    $r['logged_bad']   = str_contains($out, 'is not email or sms');
    return $r;
}
$m = mail_with([]);
check('codes go by email unless the setting says sms', 'email', $m['channel'] ?? null);
check('on your own machine: on, simulated, nothing sent, the code kept for the screen', [true, true, true, '482913', 1],
    [$m['on'] ?? null, $m['sim'] ?? null, $m['sent'] ?? null, $m['shown'] ?? null, $m['outbox'] ?? null]);
check('logged for the developer, without the full address', [true, false], [$m['logged_code'], $m['logged_email']]);
check('by email: an account is let in when its email or (from before) its phone is confirmed', [true, false, false], $m['needs'] ?? null);
$ms = mail_with(['WAGTI_CODE_CHANNEL' => 'sms']);
check('WAGTI_CODE_CHANNEL=sms: the SMS path as before (the phone must be confirmed; an email does not count)',
    ['sms', true, [true, true, false]], [$ms['channel'] ?? null, $ms['on'] ?? null, $ms['needs'] ?? null]);
$mp = mail_with(['MALAEB_ENV' => 'production']);
check('in production the simulated mail sender is never used: no step, nothing shown, and the log says so',
    [false, false, null, true], [$mp['on'] ?? null, $mp['sent'] ?? null, $mp['shown'] ?? null, $mp['logged_off']]);
$mo = mail_with(['WAGTI_MAIL_MODE' => 'live']);
check('a mail mode with no sender behind it is off and logged', [false, false, true], [$mo['on'] ?? null, $mo['sent'] ?? null, $mo['logged_off']]);
$mb = mail_with(['WAGTI_CODE_CHANNEL' => 'pigeon']);
check('an unknown channel falls back to email, with a log line', ['email', true], [$mb['channel'] ?? null, $mb['logged_bad']]);
require_once __DIR__ . '/../includes/mail.php';
check('an address is masked on screen and in the log', ['s•••@example.com', '•••'], [mail_mask('saud@example.com'), mail_mask('nobody')]);
$otpSrc = file_get_contents(__DIR__ . '/../includes/otp.php');
check('an email code sets email_verified_at, and only an SMS code sets phone_verified_at', true,
    (bool)preg_match("/=== 'email'\s*\?\s*\"UPDATE users SET email_verified_at[^\"]*\"\s*:\s*\"UPDATE users SET phone_verified_at/", $otpSrc));
$resetSrc = file_get_contents(__DIR__ . '/../includes/password_reset.php');
check('a reset by email does not mark the phone verified either', true,
    (bool)preg_match("/=== 'email'\s*\?\s*\"UPDATE users SET password = \?, session_epoch = session_epoch \+ 1,\s*email_verified_at/", $resetSrc));

// ---------------------------------------------------------------
echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
