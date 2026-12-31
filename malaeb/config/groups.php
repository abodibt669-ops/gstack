<?php
// ============================================================
//  config/groups.php — group booking and waiting list settings.
//
//  Group booking: one person books, pays their own share, and sends a link
//  to friends; each friend pays their share through it. The booking is
//  confirmed once every place is paid for.
//
//  Each setting can be changed in the environment without editing code:
//
//    WAGTI_GROUP_PAY_HOURS      how long friends have to pay      (default 24)
//    WAGTI_GROUP_UNPAID         what happens if they don't         (default organizer)
//        organizer  the organiser gets WAGTI_GROUP_ORGANIZER_MINUTES more to
//                   pay for the places still open; then the booking is
//                   cancelled
//        cancel     the booking is cancelled at the deadline
//    WAGTI_GROUP_ORGANIZER_MINUTES  that extra time for the organiser (default 120)
//
//  Either way the deadline is never later than GROUP_CLOSE_BEFORE_START_MINUTES
//  before the game, and the organiser's extra time ends when the game starts.
//
//  What is paid back when a group booking is cancelled is not decided yet,
//  so the site does not refund anything by itself: every paid share stays on
//  record (group_shares), and the cancellation is logged for whoever handles
//  it.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

$hours = (int)(getenv('WAGTI_GROUP_PAY_HOURS') ?: 24);
define('GROUP_PAY_HOURS', max(1, min(72, $hours)));

$policy = getenv('WAGTI_GROUP_UNPAID') ?: 'organizer';
if (!in_array($policy, ['organizer', 'cancel'], true)) {
    error_log("Wagti: WAGTI_GROUP_UNPAID={$policy} is not organizer or cancel; using organizer.");
    $policy = 'organizer';
}
define('GROUP_UNPAID_POLICY', $policy);

$minutes = (int)(getenv('WAGTI_GROUP_ORGANIZER_MINUTES') ?: 120);
define('GROUP_ORGANIZER_MINUTES', max(15, min(24 * 60, $minutes)));
unset($hours, $policy, $minutes);

// Friends stop paying this long before the game, so the court knows in time
// whether it is on.
const GROUP_CLOSE_BEFORE_START_MINUTES = 60;
// A group needs at least this long for friends to pay, so a group booking
// can only be made this far ahead of the deadline above.
const GROUP_MIN_PAY_MINUTES = 30;

// How many players can share one booking (the organiser counts as one).
const GROUP_MIN_PLAYERS = 2;
const GROUP_MAX_PLAYERS = 20;

// How many times one customer may be waiting for at once.
const WAITLIST_MAX_ACTIVE = 5;
