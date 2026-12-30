<?php
// ============================================================
//  includes/audit.php — the activity log: who did what, and from where.
//
//  One line per event, JSON after a fixed prefix so it can be grepped or
//  shipped to a log service:
//    Wagti audit: {"event":"admin.court_deleted","user":1,"role":"admin","ip":"…","court":7}
//
//  It goes to PHP's error log by default (on Apache: the site's error.log).
//  Set WAGTI_AUDIT_LOG=/path/to/audit.log to keep it in a file of its own;
//  that file must be writable by the web server and OUTSIDE the web root.
//
//  Never put a password, a code, a card detail or a session id in here.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function audit(string $event, array $details = []): void {
    $line = 'Wagti audit: ' . json_encode(array_merge([
        'event' => $event,
        'user'  => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
        'role'  => $_SESSION['role'] ?? null,
        'ip'    => substr($_SERVER['REMOTE_ADDR'] ?? 'cli', 0, 45),
    ], $details), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $file = getenv('WAGTI_AUDIT_LOG');
    if ($file) {
        // Type 3 appends to the named file. If it cannot (permissions, a bad
        // path), fall back to the normal log rather than lose the event.
        if (@error_log(date('c') . ' ' . $line . "\n", 3, $file)) return;
    }
    error_log($line);
}
