<?php
// login.php — LOGIN (logic). Fills templates/login.html.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/throttle.php';
require_once __DIR__ . '/includes/otp.php';

$error = '';
$email = '';

if (isPost()) {
    csrf_check();
    $email = input($_POST, 'email');
    $pass  = $_POST['password'] ?? '';

    if (login_blocked($conn, $email)) {
        // Refused without even looking at the password, so a guesser learns
        // nothing from trying more — not even a correct guess gets through.
        $error = __('Too many failed attempts. Please wait :minutes minutes and try again.', ['minutes' => LOGIN_LOCK_MINUTES]);
        audit('login.blocked', ['email' => throttle_key($email)]);
    } else {
        $stmt = $conn->prepare("SELECT user_id, full_name, password, role, phone FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        // No account with that email: still do one bcrypt, the same work a
        // real check does. Skipping it answered ~20x faster for unknown
        // emails, so timing the replies told anyone which emails have an
        // account, despite the identical message below.
        // (password_hash runs one bcrypt at our cost, the same work as
        // verifying a password stored at that cost.)
        if (!$user) {
            password_hash($pass, PASSWORD_DEFAULT, PASSWORD_OPTIONS);
        }

        if ($user && password_verify($pass, $user['password'])) {
            // The stored hash may have been made with older settings; refresh it
            // now, while we have the plain password in hand.
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT, PASSWORD_OPTIONS)) {
                $newHash = password_hash($pass, PASSWORD_DEFAULT, PASSWORD_OPTIONS);
                $upd = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
                $upd->bind_param("si", $newHash, $user['user_id']);
                $upd->execute();
            }

            login_succeeded($conn, $email);

            // Right password, but the mobile number on this account has never
            // been confirmed: the code step comes first, and only a right
            // code logs them in (verify.php).
            if (otp_needs_verification($conn, (int)$user['user_id'])) {
                otp_begin($conn, (int)$user['user_id'], (string)$user['phone']);
                audit('login.needs_phone_code', ['account' => (int)$user['user_id']]);
                redirect('verify.php');
            }

            loginUser($user);
            audit('login.ok');
            redirect(home_for_role($user['role']));
        }

        login_failed($conn, $email);
        audit('login.failed', ['email' => throttle_key($email)]);

        // Deliberately the same message whether or not the email exists, so this
        // page cannot be used to find out who has an account here.
        $error = __("Incorrect email or password.");
    }
}

$content = view('login.html', [
    // Queued messages too, e.g. "you were signed out" after the session timed out.
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'email'  => $email,
    'csrf'   => csrf_field(),
]);
render_page('Login', $content);
