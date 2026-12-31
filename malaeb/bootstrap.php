<?php
// ============================================================
//  bootstrap.php — the one line every page starts with.
//  It defines the MALAEB constant (the include files check for it and refuse
//  to run if someone browses straight to them), then loads the database
//  connection and the helpers, in that order.
//
//  Paths here are relative to THIS file, not to whatever page included it, so
//  admin/dashboard.php and index.php both load the same code with one line.
// ============================================================

define('MALAEB', true);

// The code uses PHP 8.1 features. On anything older the visitor would get a
// cryptic parse error, so say what is wrong instead. (8.3+ is what to run:
// see SERVER_SETUP.md section 1.)
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Wagti needs PHP 8.1 or newer (8.3+ recommended). This server runs PHP ' . PHP_VERSION . '.');
}

// Show mistakes on a development machine, never to a visitor on a real host.
// Set MALAEB_ENV=production on the server and errors go to the log only.
// Even without it, details are shown only to a browser on this same machine
// (XAMPP's http://localhost): a server someone forgot to mark as production
// still does not hand file paths and SQL to the public.
$isProduction = getenv('MALAEB_ENV') === 'production';
$showErrors   = !$isProduction
    && (PHP_SAPI === 'cli' || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true));
ini_set('display_errors', $showErrors ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Anything nobody caught (a database that went away mid-request, a bug) is
// logged in full and answered with a plain 500 page, instead of PHP's own
// output or a blank screen.
set_exception_handler(function (Throwable $e) use ($showErrors): void {
    error_log('Wagti: uncaught ' . get_class($e) . ': ' . $e->getMessage()
              . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo $showErrors
        ? (string)$e
        : (function_exists('__') ? __('Something went wrong. Please try again.') : 'Something went wrong. Please try again.');
});

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/config/payments.php';
require_once __DIR__ . '/includes/http.php';
require_once __DIR__ . '/includes/audit.php';
// Before anything is printed or a session cookie is set: plain HTTP on
// production goes to HTTPS first, then every response gets its headers.
force_https($isProduction);
send_security_headers($isProduction);
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/validation.php';
require_once __DIR__ . '/includes/template.php';
require_once __DIR__ . '/includes/payments.php';
require_once __DIR__ . '/includes/schema.php';     // has a feature's migration run?
require_once __DIR__ . '/config/features.php';     // the settings of the later features
require_once __DIR__ . '/includes/prices.php';     // cheaper quiet hours
require_once __DIR__ . '/includes/series.php';     // the fixed weekly booking
require_once __DIR__ . '/includes/players.php';    // player cards, ratings, points
require_once __DIR__ . '/includes/requests.php';   // «ناقصنا لاعب»
require_once __DIR__ . '/includes/tournaments.php'; // small tournaments
require_once __DIR__ . '/includes/groups.php';     // group booking + the waiting list
require_once __DIR__ . '/includes/extras.php';     // extras with a booking
require_once __DIR__ . '/includes/refunds.php';    // the refund policy
require_once __DIR__ . '/includes/numbers.php';    // the owner numbers page
require_once __DIR__ . '/includes/matches.php';    // open matches by level, the district ranking
require_once __DIR__ . '/includes/social.php';     // friends, block, report, players near you
require_once __DIR__ . '/includes/teams.php';      // teams, challenges, the team ranking
require_once __DIR__ . '/includes/leagues.php';    // monthly district tournaments, results both sides confirm
require_once __DIR__ . '/includes/titles.php';
require_once __DIR__ . '/includes/manual.php';     // bookings taken by phone or WhatsApp
require_once __DIR__ . '/includes/reminders.php';  // the text before the time
require_once __DIR__ . '/includes/storms.php';     // dust storm: move for free
require_once __DIR__ . '/includes/amenities.php';  // covered, air-conditioned
require_once __DIR__ . '/includes/companies.php';  // company packages, monthly invoice
require_once __DIR__ . '/includes/coaches.php';    // a coach with the court
require_once __DIR__ . '/includes/referrals.php';  // invite a friend
require_once __DIR__ . '/includes/lastminute.php'; // last-minute prices and alerts     // titles on the player card
