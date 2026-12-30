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
