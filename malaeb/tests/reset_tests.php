<?php
// ============================================================
//  reset_tests.php — the forgotten-password flow's decisions.
//
//  Run it from the malaeb folder:   php tests/reset_tests.php
//
//  The point of most of these: for an email with no account, the reset
//  screens must move exactly like they do for a real one (same tries, same
//  expiry, same resend wait), so the reset cannot be used to find out who
//  has an account. The stranger's path needs no database, so it runs here;
//  the real account's path is covered end to end against the site.
// ============================================================

define('MALAEB', true);
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/password_reset.php';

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

// reset_check() only touches the database for a real account; a stranger's
// session never reaches it, so an unconnected handle is enough here.
$noDb = (new ReflectionClass('mysqli'))->newInstanceWithoutConstructor();
$root = dirname(__DIR__);
$t0   = time();
$stranger = fn(array $o = []) => array_merge(['uid' => 0, 'sent_at' => $t0, 'tries' => OTP_MAX_TRIES, 'verified_at' => null], $o);

// ---------------------------------------------------------------
echo "\nA stranger's reset (an email with no account)\n";
// ---------------------------------------------------------------
$_SESSION = ['reset' => $stranger()];
$seen = [];
for ($i = 0; $i < 4; $i++) $seen[] = implode(':', reset_check($noDb, '123456'));
check('three tries, then "no tries left", exactly like a real account', ['wrong:2', 'wrong:1', 'wrong:0', 'spent:0'], $seen);
check('a guess is never accepted', null, $_SESSION['reset']['verified_at']);

$_SESSION = ['reset' => $stranger()];
check('five digits is a slip, not a try, for strangers too',
    ['malformed:3', 3], [implode(':', reset_check($noDb, '12345')), $_SESSION['reset']['tries']]);

$_SESSION = ['reset' => $stranger(['sent_at' => $t0 - OTP_TTL_MINUTES * 60 - 1])];
check('after 10 minutes the code "expires" for strangers too', 'expired', reset_check($noDb, '123456')['result']);

check('the resend wait counts down the same way', [30, 10, 0],
    [reset_wait($stranger(), $t0), reset_wait($stranger(), $t0 + 20), reset_wait($stranger(), $t0 + 45)]);

$_SESSION = ['reset' => $stranger(['tries' => 0, 'sent_at' => $t0 - 40])];
$r = reset_resend($noDb);
check('asking for a new code says "sent" and gives back three tries, as for a real account',
    [true, 30, null, OTP_MAX_TRIES], [$r['ok'], $r['wait'], $r['sim_code'], $_SESSION['reset']['tries']]);
check('and asking again at once has to wait', [false, 30], (fn($x) => [$x['ok'], $x['wait']])(reset_resend($noDb)));

$_SESSION = ['reset' => $stranger(['verified_at' => $t0])];
check('a stranger can never reach the new-password step', null, reset_verified_user($noDb));
$_SESSION = [];
check('without a reset in progress nothing is accepted', 'none', reset_check($noDb, '123456')['result']);

// ---------------------------------------------------------------
echo "\nCodes and pages\n";
// ---------------------------------------------------------------
$src = file_get_contents("$root/includes/password_reset.php");
preg_match_all('/otp_(send|verify)\([^;]*;/', $src, $m);
check('every code the reset sends or checks is a reset code, never a sign-up code',
    true, count($m[0]) === 3 && count(array_filter($m[0], fn($c) => str_contains($c, "'reset'"))) === 3);
check('admin accounts are never reset by text message (a SIM swap would give away the site)',
    true, str_contains($src, "\$user['role'] !== 'admin'"));
check('the code screen shows no phone number (that would reveal the account exists)',
    false, str_contains(file_get_contents("$root/reset_code.php"), 'otp_mask_phone'));
check('the new password follows the same rules as sign-up',
    [true, true], [str_contains(file_get_contents("$root/reset_password.php"), 'password_problem('),
                   str_contains(file_get_contents("$root/register.php"), 'password_problem(')]);
check('saving it ends every other sign-in of the account', true, str_contains($src, 'session_epoch = session_epoch + 1'));
check('password rules: too short, too long, fine',
    [__('Password must be at least 8 characters.'), __('Password is too long.'), ''],
    [password_problem('short'), password_problem(str_repeat('x', 201)), password_problem('long enough')]);

// ---------------------------------------------------------------
echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
