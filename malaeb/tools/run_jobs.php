<?php
// ============================================================
//  tools/run_jobs.php — the timed jobs, for a schedule (cron / Task Scheduler).
//
//      php tools/run_jobs.php
//
//  The pages run the same two jobs whenever someone opens them, so nothing
//  breaks without a schedule; a schedule just makes them on time when the
//  site is quiet (a waiting-list text at 3am, a group cancelled right at its
//  deadline). Every five minutes is plenty:
//
//      */5 * * * *  cd /path/to/malaeb && php tools/run_jobs.php
//
//  Run it with the same MALAEB_DB_* (and WAGTI_*) environment as the site.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MALAEB', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/payments.php';
require_once __DIR__ . '/../includes/i18n.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/template.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../config/features.php';
require_once __DIR__ . '/../includes/schema.php';
require_once __DIR__ . '/../includes/prices.php';
require_once __DIR__ . '/../includes/groups.php';
require_once __DIR__ . '/../includes/players.php';
require_once __DIR__ . '/../includes/series.php';
require_once __DIR__ . '/../includes/tournaments.php';
require_once __DIR__ . '/../includes/extras.php';
require_once __DIR__ . '/../includes/refunds.php';
require_once __DIR__ . '/../includes/sms.php';
require_once __DIR__ . '/../includes/requests.php';
require_once __DIR__ . '/../includes/matches.php';
require_once __DIR__ . '/../includes/social.php';
require_once __DIR__ . '/../includes/teams.php';
require_once __DIR__ . '/../includes/leagues.php';
require_once __DIR__ . '/../includes/slots.php';
require_once __DIR__ . '/../includes/waitlist.php';
require_once __DIR__ . '/../includes/manual.php';
require_once __DIR__ . '/../includes/reminders.php';
require_once __DIR__ . '/../includes/coaches.php';
require_once __DIR__ . '/../includes/companies.php';
require_once __DIR__ . '/../includes/referrals.php';
require_once __DIR__ . '/../includes/lastminute.php';

if (!groups_ready($conn)) {
    fwrite(STDERR, "Group booking and the waiting list are off: run migrations/005_group_booking_and_waitlist.sql first.\n");
    exit(1);
}
group_settle($conn);
$told = waitlist_sweep($conn);
$points = points_award_matches($conn);
$refunded = refunds_settle($conn);
$scheduled = league_schedule_due($conn);
$expired = results_expire($conn);
$reminded = reminders_send($conn);
$invoiced = companies_invoice($conn);
$referred = referrals_settle($conn);
$dealt    = lastminute_alerts($conn);
fwrite(STDOUT, date('Y-m-d H:i') . " group bookings settled; {$told} waiting-list alert(s) sent; {$points} match point award(s); " . number_format($refunded / 100, 2) . " SAR of late-cancel refunds made; "
             . "{$scheduled} monthly tournament schedule(s) made; {$expired} unagreed result(s) closed; {$reminded} reminder(s) sent; {$invoiced} company invoice(s) made; {$referred} invite credit(s) given; {$dealt} last-minute alert(s) sent.\n");
