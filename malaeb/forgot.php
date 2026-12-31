<?php
// forgot.php — FORGOT PASSWORD, step 1 of 3 (logic). Fills templates/forgot.html.
// Takes an email and moves on to the code screen, saying the same thing
// whether or not the email has an account (includes/password_reset.php).
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/password_reset.php';

if (isLoggedIn()) {
    redirect(home_for_role($_SESSION['role'] ?? ''));
}

$error = '';
$email = '';

if (isPost()) {
    csrf_check();
    $email = input($_POST, 'email');
    if (!otp_enabled($conn)) {
        // No way to send a code (production without an SMS sender, or an old
        // database). Honest, and the same answer for every email.
        $error = CODE_CHANNEL === 'email'
            ? __('Resetting a password by email is not available yet. Please contact us to reset it.')
            : __('Resetting a password by text message is not available yet. Please contact us to reset it.');
    } elseif (!valid_email($email)) {
        $error = __('Please enter a valid email address.');
    } else {
        reset_start($conn, $email);
        redirect('reset_code.php');
    }
}

$content = view('forgot.html', [
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'email'  => $email,
    'intro'  => CODE_CHANNEL === 'email'
        ? __('Enter the email you signed up with. If it has a Wagti account, we will email a 6-digit code to it.')
        : __('Enter the email you signed up with. If it has a Wagti account, we will text a 6-digit code to the phone number on it.'),
    'csrf'   => csrf_field(),
]);
render_page('Forgot your password?', $content);
