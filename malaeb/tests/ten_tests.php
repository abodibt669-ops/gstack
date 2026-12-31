<?php
// ============================================================
//  ten_tests.php — the rules of the ten newer parts that need no database:
//  dearer hours, the coach's fee, the last-minute cut, the invite credit's
//  cap, the labels on the owner's lists, and the safe defaults in
//  config/features.php (nothing costs the owner or Wagti until decided).
//
//  Run it from the malaeb folder:   php tests/ten_tests.php
//
//  The flows against the database (a company booking weekly on invoice, a
//  coach booked with a court, a friend's first game, a last-minute alert)
//  run in the browser; see README.md.
// ============================================================

define('MALAEB', true);
date_default_timezone_set('Asia/Riyadh');
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/features.php';
require_once __DIR__ . '/../includes/prices.php';
require_once __DIR__ . '/../includes/template.php';
require_once __DIR__ . '/../includes/refunds.php';
require_once __DIR__ . '/../includes/manual.php';
require_once __DIR__ . '/../includes/amenities.php';
require_once __DIR__ . '/../includes/coaches.php';
require_once __DIR__ . '/../includes/lastminute.php';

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

// ---------------------------------------------------------------
echo "\nSafe defaults (config/features.php)\n";
// ---------------------------------------------------------------
check('reminder 2 hours before', 2, REMINDER_HOURS);
check('a company discount is 0 until decided', 0, COMPANY_DISCOUNT_PERCENT);
check('invite credit: 10 SAR each, 90 days, Wagti pays', [10, 90, 'wagti'], [REFERRAL_CREDIT_SAR, REFERRAL_CREDIT_DAYS, REFERRAL_PAID_BY]);
check('invite credit takes at most half a booking, 10 friends', [50, 10], [REFERRAL_MAX_PERCENT, REFERRAL_MAX_FRIENDS]);
check('last-minute: 10% within 60 minutes, the owner pays', [10, 60, 'owner'], [LAST_MINUTE_PERCENT, LAST_MINUTE_MINUTES, LAST_MINUTE_PAID_BY]);
check('last-minute alerts: 10 players per hour, 1 a day each', [10, 1], [LAST_MINUTE_ALERT_MAX, LAST_MINUTE_ALERTS_PER_DAY]);
check('storm move up to 14 days on', 14, STORM_MOVE_DAYS);
check('coach fee 50 to 400 SAR an hour', [50, 400], [COACH_FEE_MIN, COACH_FEE_MAX]);
check('a price by time can be at most 3 times the court\'s', 3, PRICE_RULE_MAX_TIMES);
check('bookings not paid on Wagti are never refunded by it', ['group', 'tournament', 'outside', 'invoice'], NOT_PAID_HERE);

// ---------------------------------------------------------------
echo "\nPrices by time of day\n";
// ---------------------------------------------------------------
$evening = [['days' => 'sun,mon,tue,wed,thu,fri,sat', 'start_time' => '20:00:00', 'end_time' => '23:00:00', 'price_per_hour' => 240]];
check('a dearer evening hour costs the dearer price', 240.0, price_for_slot(180, $evening, '2027-01-03', '20:00', '21:00'));
check('half in, half out', 210.0, price_for_slot(180, $evening, '2027-01-03', '19:30', '20:30'));
$two = array_merge($evening, [['days' => 'sun,mon,tue,wed,thu,fri,sat', 'start_time' => '20:00:00', 'end_time' => '21:00:00', 'price_per_hour' => 200]]);
check('two rules on one hour: the cheaper wins', 200.0, price_for_slot(180, $two, '2027-01-03', '20:00', '21:00'));
check('the list marks it dearer', true, str_contains(price_rules_html([['days' => 'sun', 'start_time' => '20:00:00', 'end_time' => '23:00:00', 'price_per_hour' => 240]], 180), 'price-tag-high'));

// ---------------------------------------------------------------
echo "\nCoach, last-minute cut, labels\n";
// ---------------------------------------------------------------
check('coach fee for an hour and a half', 225.0, coach_fee(['fee_per_hour' => 150], '18:00', '19:30'));
check('coach fee past midnight', 300.0, coach_fee(['fee_per_hour' => 150], '23:00', '01:00'));
check('no coaches: no field', '', coach_field_html([]));
check('the coach field carries the fee for the live price', true, str_contains(coach_field_html([['coach_id' => 1, 'fee_per_hour' => 150, 'district' => null, 'full_name' => 'A']]), 'data-fee="150"'));
check('last-minute cut on 120 SAR', 12.0, lastminute_off(120.0, 10));
check('no percent, no cut', 0.0, lastminute_off(120.0, 0));
check('a WhatsApp booking is tagged', true, str_contains(manual_tag_html('whatsapp'), 'WhatsApp'));
check('covered + AC badges', 2, substr_count(amenities_badges_html(['is_covered' => 1, 'has_ac' => 1]), 'class="amenity amenity-'));
check('an open-air court says so', true, str_contains(amenities_badges_html(['is_covered' => 0, 'has_ac' => 0]), 'amenity-open'));

echo "\n----------------------------------------------\n";
echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
