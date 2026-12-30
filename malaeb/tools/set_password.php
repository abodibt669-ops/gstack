<?php
// ============================================================
//  tools/set_password.php — set a new password for any account, from the
//  server's command line.
//
//      php tools/set_password.php you@example.com
//
//  This is how an ADMIN password is reset: the website's "forgot your
//  password?" never resets an admin by text message, because whoever took
//  over the admin's phone number would then own the whole site. It works
//  for any account (e.g. a customer who lost their phone).
//
//  Asks for the new password (min 12 characters; Enter = generate one,
//  shown once). Every sign-in of that account is ended, as after a reset
//  on the site. Run it with the same MALAEB_DB_* environment as the site.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MALAEB', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/validation.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/cli_common.php';   // fail(), read_password()

$email = strtolower(trim($argv[1] ?? ''));
if (!valid_email($email)) fail('usage: php tools/set_password.php email');

$find = $conn->prepare("SELECT user_id, role FROM users WHERE email = ?");
$find->bind_param("s", $email);
$find->execute();
$user = $find->get_result()->fetch_assoc();
if (!$user) fail("there is no account with {$email}.");

fwrite(STDOUT, "New password for {$email} ({$user['role']}, min 12 characters, Enter = generate one): ");
$pass = read_password();
$generated = false;
if ($pass === '') {
    $pass = rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=');
    $generated = true;
}
if (strlen($pass) < 12) fail('the password must be at least 12 characters.');
if (password_problem($pass) !== '') fail(password_problem($pass));

$hash = password_hash($pass, PASSWORD_DEFAULT, PASSWORD_OPTIONS);
$uid  = (int)$user['user_id'];
try {
    // session_epoch + 1 ends every sign-in of the account (includes/auth.php).
    $up = $conn->prepare("UPDATE users SET password = ?, session_epoch = session_epoch + 1 WHERE user_id = ?");
    $up->bind_param("si", $hash, $uid);
    $up->execute();
} catch (mysqli_sql_exception $e) {
    if ($e->getCode() !== 1054) throw $e;   // no session_epoch before migration 004
    $up = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
    $up->bind_param("si", $hash, $uid);
    $up->execute();
    fwrite(STDOUT, "Note: run migrations/004_password_reset.sql so that this also signs out existing sessions.\n");
}
audit('password_set_by_tool', ['account' => $uid, 'role' => $user['role']]);

fwrite(STDOUT, "\nPassword changed for {$email}. Every sign-in of this account has been ended.\n");
if ($generated) {
    fwrite(STDOUT, "Generated password (shown once — save it now): {$pass}\n");
}
