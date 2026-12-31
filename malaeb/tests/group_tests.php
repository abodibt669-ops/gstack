<?php
// ============================================================
//  group_tests.php — group booking and the waiting list: the decisions
//  that need no database (shares, deadlines, where a group stands, the
//  return to the link after logging in, the settings' defaults).
//
//  Run it from the malaeb folder:   php tests/group_tests.php
//
//  The flows themselves (book for a group, friends pay, deadline, waiting
//  list alert) run against the site in the browser; see README.md.
// ============================================================

define('MALAEB', true);
foreach (['WAGTI_GROUP_PAY_HOURS', 'WAGTI_GROUP_UNPAID', 'WAGTI_GROUP_ORGANIZER_MINUTES', 'MALAEB_ENV', 'WAGTI_SMS_MODE', 'WAGTI_MAIL_MODE', 'WAGTI_CODE_CHANNEL'] as $k) putenv($k);
require_once __DIR__ . '/../config/payments.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/groups.php';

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
$at = fn(string $s) => new DateTimeImmutable($s);
$fmt = fn(?DateTimeImmutable $d) => $d?->format('Y-m-d H:i');

// ---------------------------------------------------------------
echo "\nSettings and their defaults (config/groups.php)\n";
// ---------------------------------------------------------------
check('friends have 24 hours to pay by default', 24, GROUP_PAY_HOURS);
check('by default the organiser may pay the open places after the deadline', 'organizer', GROUP_UNPAID_POLICY);
check('and has 120 minutes for it', 120, GROUP_ORGANIZER_MINUTES);
check('friends stop paying 60 minutes before the game', 60, GROUP_CLOSE_BEFORE_START_MINUTES);
check('a group is 2 to 20 players', [2, 20], [GROUP_MIN_PLAYERS, GROUP_MAX_PLAYERS]);
$php = PHP_BINARY;
$policyWith = fn(string $v) => trim((string)shell_exec('WAGTI_GROUP_UNPAID=' . escapeshellarg($v) . ' ' . escapeshellarg($php)
    . ' -r ' . escapeshellarg('define("MALAEB", true); require "' . __DIR__ . '/../config/groups.php"; echo GROUP_UNPAID_POLICY;') . ' 2>/dev/null'));
check("WAGTI_GROUP_UNPAID=cancel switches to cancelling at the deadline", 'cancel', $policyWith('cancel'));
check('an unknown value falls back to the default rather than to no rule', 'organizer', $policyWith('refund-everyone'));

// ---------------------------------------------------------------
echo "\nShares add up to exactly the price\n";
// ---------------------------------------------------------------
foreach ([[18000, 3], [10000, 3], [7500, 4], [9000, 7], [12000, 20]] as [$total, $n]) {
    [$first, $each] = group_split($total, $n);
    check("{$total} halalas between {$n}: shares sum to the total, organiser takes the rounding",
        [$total, true], [$first + $each * ($n - 1), $first >= $each && $first - $each < $n]);
}
check('180 SAR between 3 is 60 each', [6000, 6000], group_split(18000, 3));
check('100 SAR between 3: 33.34 for the organiser, 33.33 each for the others', [3334, 3333], group_split(10000, 3));

// ---------------------------------------------------------------
echo "\nThe deadline for friends\n";
// ---------------------------------------------------------------
$now = $at('2027-01-10 12:00');
check('a game days away: friends have 24 hours', '2027-01-11 12:00', $fmt(group_pay_by($now, $at('2027-01-14 20:00'))));
check('a game tonight: friends pay until an hour before it', '2027-01-10 19:00', $fmt(group_pay_by($now, $at('2027-01-10 20:00'))));
check('90 minutes ahead is just enough (30 to pay, then the hour before)', '2027-01-10 12:30', $fmt(group_pay_by($now, $at('2027-01-10 13:30'))));
check('80 minutes ahead is too late for a group', null, group_pay_by($now, $at('2027-01-10 13:20')));

$payBy = $at('2027-01-11 12:00');
check("'organizer': the slot is held 120 minutes past the deadline", '2027-01-11 14:00', $fmt(group_hold_until($payBy, $at('2027-01-14 20:00'), 'organizer')));
check("'organizer': never past the start of the game", '2027-01-11 13:00', $fmt(group_hold_until($payBy, $at('2027-01-11 13:00'), 'organizer')));
check("'cancel': the hold ends at the deadline", '2027-01-11 12:00', $fmt(group_hold_until($payBy, $at('2027-01-14 20:00'), 'cancel')));

// ---------------------------------------------------------------
echo "\nWhere a group stands\n";
// ---------------------------------------------------------------
$g = fn(array $o) => array_merge(['status' => 'pending', 'hold_until' => '2027-01-11 14:00', 'pay_by' => '2027-01-11 12:00'], $o);
check('organiser has not paid yet', 'unpaid', group_stage($g(['hold_until' => null]), $at('2027-01-10 12:00')));
check('before the deadline: friends paying', 'collecting', group_stage($g([]), $at('2027-01-11 11:59')));
check("after it, in the organiser's extra time", 'organizer', group_stage($g([]), $at('2027-01-11 12:00')));
check('after the extra time: cancelled', 'cancelled', group_stage($g([]), $at('2027-01-11 14:00')));
check('confirmed stays confirmed', 'confirmed', group_stage($g(['status' => 'confirmed']), $at('2027-01-12 00:00')));
check('a cancelled booking is a cancelled group', 'cancelled', group_stage($g(['status' => 'cancelled']), $at('2027-01-10 00:00')));

// ---------------------------------------------------------------
echo "\nThe link\n";
// ---------------------------------------------------------------
$t1 = group_new_token(); $t2 = group_new_token();
check('a link token is 32 hex characters, and a new one each time', [true, true], [group_token_ok($t1), $t1 !== $t2]);
check('anything else is refused', [false, false, false], [group_token_ok('abc'), group_token_ok(str_repeat('g', 32)), group_token_ok($t1 . "'")]);

$_SESSION = [];
remember_return_to('group.php?t=' . $t1);
check('after logging in, a friend goes back to the group link', 'group.php?t=' . $t1, after_login('customer'));
check('only once', 'courts.php', after_login('customer'));
foreach (['https://evil.example/group.php?t=' . $t1, '//evil.example', 'group.php?t=' . $t1 . '&x=1', 'admin/dashboard.php', 'javascript:alert(1)'] as $bad) {
    remember_return_to($bad);
    $_SESSION['return_to'] ??= $bad;                    // even if something stored it directly
    check("never sent to {$bad}", 'owner/dashboard.php', after_login('owner'));
}

// ---------------------------------------------------------------
echo "\nTexts\n";
// ---------------------------------------------------------------
$both = in_both_langs(fn() => __('Waiting list'));
check('a text says it in Arabic, then English', "قائمة الانتظار\nWaiting list", $both);
check('and leaves the page in its own language afterwards', 'en', current_lang());
$GLOBALS['wagti_sms_outbox'] = [];
$sent = sms_notify('0551112222', 'hello');
check('simulated texts are kept (and logged), never sent', [true, 1], [$sent, count($GLOBALS['wagti_sms_outbox'])]);
check('no number, no text', false, sms_notify('', 'hello'));

// ---------------------------------------------------------------
echo "\nThe slot check\n";
// ---------------------------------------------------------------
check('confirmed bookings and fresh holds take a slot', true,
    str_contains(slot_busy('b'), "b.status = 'confirmed'") && str_contains(slot_busy('b'), 'INTERVAL ' . PENDING_HOLD_MINUTES . ' MINUTE'));

echo "\n" . str_repeat('-', 46) . "\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
