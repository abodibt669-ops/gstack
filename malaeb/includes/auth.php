<?php
// just some helper functions for sessions/login checks

defined('MALAEB') or exit('Direct access is not allowed.');

require_once __DIR__ . '/http.php';

// A signed-in session ends after this long without a request, and after
// this long in total however busy it is, so a session left open on a shared
// or lost phone, or a stolen cookie, stops working on its own.
const SESSION_IDLE_MINUTES = 60;
const SESSION_MAX_HOURS    = 12;

if (session_status() === PHP_SESSION_NONE) {
    // Lock the session cookie down BEFORE the session starts, otherwise these
    // settings are ignored. HttpOnly keeps JavaScript (and therefore any XSS
    // that slips through) from reading the cookie; SameSite=Lax stops another
    // site from riding along on the customer's session.
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => request_is_https(),   // includes HTTPS ended at a proxy/CDN
        'path'     => '/',
    ]);
    // Strict mode: refuse a session id this server never issued, instead of
    // adopting it. Without it, someone who plants an id of their choosing in
    // a victim's browser knows the victim's session id in advance.
    // use_only_cookies: never take the id from the URL, where it would leak
    // through links, logs and the Referer header.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    // Keep the server-side file at least as long as the idle limit allows.
    ini_set('session.gc_maxlifetime', (string)(SESSION_IDLE_MINUTES * 60));
    session_start();

    $now = time();
    if (isset($_SESSION['user_id'])) {
        $idle = $now - (int)($_SESSION['seen_at'] ?? $now);
        $age  = $now - (int)($_SESSION['signed_in_at'] ?? $now);
        if ($idle > SESSION_IDLE_MINUTES * 60 || $age > SESSION_MAX_HOURS * 3600) {
            $_SESSION = [];
            session_regenerate_id(true);
            flash('error', __('You were signed out after a while without activity. Please log in again.'));
        } else {
            // The account's password changed since this session signed in (or
            // the account is gone): this session belongs to before, so it ends.
            // That is what makes a password reset lock out whoever else was in.
            $epoch = account_session_epoch((int)$_SESSION['user_id']);
            if ($epoch === null || ($epoch >= 0 && $epoch !== (int)($_SESSION['epoch'] ?? 0))) {
                $_SESSION = [];
                session_regenerate_id(true);
                flash('error', __('You were signed out because the password on this account was changed. Please log in again.'));
            }
        }
    }
    $_SESSION['seen_at'] = $now;
}

// users.session_epoch: a number that goes up whenever the account's password
// changes. Each session remembers the value it signed in under; a session
// holding an older one is ended on its next request (see above).
// Returns the current value, null when the account no longer exists, or -1
// when the database predates migrations/004_password_reset.sql (then the
// check is skipped rather than signing everyone out).
function account_session_epoch(int $userId): ?int {
    global $conn;
    if (!($conn instanceof mysqli)) return -1;
    try {
        $stmt = $conn->prepare("SELECT session_epoch FROM users WHERE user_id = ?");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row ? (int)$row['session_epoch'] : null;
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1054) throw $e;   // 1054 = unknown column
        error_log('Wagti: sign-outs after a password change need migrations/004_password_reset.sql.');
        return -1;
    }
}

function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function isAdmin(): bool {
    return isLoggedIn() && ($_SESSION['role'] ?? '') === 'admin';
}

// Court owners get their own dashboard. Admin counts as an owner for access
// purposes so support staff can open an owner page, but ownership of a court
// is always checked against owner_id separately — being admin never silently
// makes you the owner of someone's court.
function isOwner(): bool {
    return isLoggedIn() && in_array($_SESSION['role'] ?? '', ['owner', 'admin'], true);
}

// Start a freshly-identified session for a user who just proved who they are.
// The new session id matters: without it, an attacker who plants a known
// session id in the victim's browser still holds a valid one after they log in.
function loginUser(array $user): void {
    session_regenerate_id(true);
    unset($_SESSION['verify_user_id'], $_SESSION['otp_sim_code']);
    $_SESSION['user_id']   = (int)$user['user_id'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role']      = $user['role'];
    $_SESSION['signed_in_at'] = time();
    $_SESSION['epoch'] = max(0, account_session_epoch((int)$user['user_id']) ?? 0);
}

// Where each role lands after logging in.
function home_for_role(string $role): string {
    return ['admin' => 'admin/dashboard.php', 'owner' => 'owner/dashboard.php'][$role] ?? 'courts.php';
}

// A page that needs an account first (a friend opening a group booking link, a
// visitor tapping "Book" on a court) leaves its address here, and logging in
// (or signing up) returns to it. Only these few kinds of address are accepted,
// so this can never send anyone to another site or to a page of an attacker's
// choosing.
function return_to_ok(string $path): bool {
    return (bool)preg_match('#^(group\.php\?t=[0-9a-f]{32}|(tournament|team|player)\.php\?id=[1-9][0-9]{0,9}|booking\.php\?court_id=[1-9][0-9]{0,9}(&date=\d{4}-\d\d-\d\d&start=\d\d(:|%3A)\d\d&end=\d\d(:|%3A)\d\d)?|(my_bookings|player|open_matches|ranking|friends|teams)\.php)$#', $path);
}

function remember_return_to(string $path): void {
    if (return_to_ok($path)) $_SESSION['return_to'] = $path;
}

function after_login(string $role): string {
    $to = (string)($_SESSION['return_to'] ?? '');
    unset($_SESSION['return_to']);
    return return_to_ok($to) ? $to : home_for_role($role);
}

function logoutUser(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}

// $base is '' for pages at the site root and '../' for pages inside /admin,
// the same convention render_page() uses. Hardcoding '../index.php' meant this
// redirect only pointed somewhere real from one directory.
function requireLogin(string $base = ''): void {
    if (!isLoggedIn()) {
        // Back to this page after logging in, if it is one return_to_ok() allows.
        if ($base === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $q = (string)($_SERVER['QUERY_STRING'] ?? '');
            remember_return_to(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) . ($q !== '' ? "?$q" : ''));
        }
        redirect($base . 'login.php');
    }
}

function requireAdmin(string $base = ''): void {
    if (!isAdmin()) {
        redirect($base . 'index.php');
    }
}

function requireOwner(string $base = ''): void {
    if (!isOwner()) {
        redirect($base . 'index.php');
    }
}

// Load a court only if this user is allowed to manage it. Returns null when the
// court doesn't exist OR belongs to someone else — deliberately the same answer,
// so nobody can probe which court ids exist by watching the error change.
function ownedCourt(mysqli $conn, int $courtId): ?array {
    $sql    = "SELECT * FROM courts WHERE court_id = ?";
    $params = [$courtId];
    $types  = "i";
    if (($_SESSION['role'] ?? '') !== 'admin') {
        $sql     .= " AND owner_id = ?";
        $params[] = (int)$_SESSION['user_id'];
        $types   .= "i";
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// One place that sends a redirect, so we never forget the exit() that stops the
// rest of the page from running (and being sent) after a Location header.
function redirect(string $path): never {
    header('Location: ' . $path);
    exit;
}

function isPost(): bool {
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

// ---------------------------------------------------------------
//  Flash messages: a one-line note stored in the session, shown on the next
//  page, then thrown away. This is what lets every form finish with a redirect
//  instead of rendering the result directly. Rendering it directly means that
//  refreshing the page re-submits the whole form — the browser even warns
//  about it — which is how one click turns into two bookings.
// ---------------------------------------------------------------

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

// Returns the queued messages as ready-to-print HTML and clears the queue.
function take_flash(): Html {
    $out = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $out .= ($f['type'] === 'success' ? alert_success($f['message']) : alert_error($f['message']))->html;
    }
    unset($_SESSION['flash']);
    return raw($out);
}

// ---------------------------------------------------------------
//  CSRF ("cross-site request forgery") protection
//  Another site can make the customer's browser submit a form to us, and the
//  browser helpfully attaches their session cookie. The defence is a secret
//  token that only our own pages know, checked on every write.
// ---------------------------------------------------------------

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): Html {
    return raw('<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">');
}

// Call this at the top of every POST handler. hash_equals compares in constant
// time so the token cannot be guessed one character at a time.
function csrf_check(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);   // 403, not 419: Apache turns unknown codes into 500
        exit(__('Your session expired, or this form was submitted from another site. Please go back and try again.'));
    }
}
