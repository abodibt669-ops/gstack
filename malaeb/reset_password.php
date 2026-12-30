<?php
// reset_password.php — FORGOT PASSWORD, step 3 of 3 (logic). Fills
// templates/reset_password.html. Only reachable within RESET_CHOOSE_MINUTES
// of typing the right code; saving signs this browser in and ends every
// other sign-in of the account.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/password_reset.php';

if (isLoggedIn()) {
    redirect(home_for_role($_SESSION['role'] ?? ''));
}
$user = reset_verified_user($conn);
if (!$user) {
    flash('error', __('That reset has expired. Please start again.'));
    redirect('forgot.php');
}

$error = '';
if (isPost()) {
    csrf_check();
    $pass    = $_POST['password'] ?? '';
    $confirm = $_POST['password_confirm'] ?? '';
    // The same rules as sign-up (password_problem in includes/validation.php).
    $error = password_problem($pass);
    if ($error === '' && !hash_equals($pass, $confirm)) {
        $error = __('The two passwords do not match.');
    }
    if ($error === '') {
        reset_complete($conn, $user, $pass);
        flash('success', __('Your password was changed and you are signed in. Any other device signed in to this account was signed out.'));
        redirect(home_for_role($user['role']));
    }
}

$content = view('reset_password.html', [
    'alerts' => $error ? alert_error($error) : '',
    'csrf'   => csrf_field(),
]);
render_page('Choose a new password', $content);
