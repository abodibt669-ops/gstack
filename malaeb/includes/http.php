<?php
// ============================================================
//  includes/http.php — transport and response headers for every page.
//
//  Sent from PHP rather than only from .htaccess, so they also arrive on a
//  host that ignores .htaccess (nginx, some PHP-FPM setups).
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// True when the visitor's connection to us is HTTPS. Behind a proxy or CDN
// that terminates TLS (Cloudflare, a load balancer), PHP itself sees plain
// HTTP and the proxy says what the visitor used in X-Forwarded-Proto. A
// visitor can forge that header, but only for their own request: it can
// make their own cookie Secure or skip their own redirect, nothing more.
function request_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (($_SERVER['SERVER_PORT'] ?? '') == 443) return true;
    return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

// Every script and stylesheet the site uses is a file on this site, and no
// page has inline script or style, so the policy can be strict: injected
// markup cannot run code or load anything from elsewhere even if some
// future page forgets to escape. form-action is left out on purpose: the
// booking form ends in a redirect to Moyasar's payment page, and browsers
// apply form-action to redirects too.
const CONTENT_SECURITY_POLICY =
    "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
  . "font-src 'self'; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'";

function send_security_headers(bool $production): void {
    if (headers_sent()) return;
    header_remove('X-Powered-By');
    header('Content-Security-Policy: ' . CONTENT_SECURITY_POLICY);
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    // Browsers remember this and refuse plain HTTP to the site from then on.
    // Production over HTTPS only, so a local XAMPP never gets pinned to it.
    if ($production && request_is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
}

// On production every plain-HTTP request is sent to the HTTPS address. The
// host comes from WAGTI_BASE_URL (our own setting), never from the request's
// Host header, which the visitor chooses. Without an https:// base URL there
// is no safe place to send them, and the log says so (payments are already
// off in that case, see config/payments.php).
function force_https(bool $production): void {
    if (!$production || PHP_SAPI === 'cli' || request_is_https()) return;
    $base = parse_url(WAGTI_BASE_URL) ?: [];
    if (($base['scheme'] ?? '') !== 'https' || empty($base['host'])) {
        error_log('Wagti: cannot force HTTPS without WAGTI_BASE_URL set to the https:// address.');
        return;
    }
    $target = 'https://' . $base['host'] . (isset($base['port']) ? ':' . (int)$base['port'] : '')
            . ($_SERVER['REQUEST_URI'] ?? '/');
    header('Location: ' . $target, true, 301);
    exit;
}
