<?php
// reset_code.php — FORGOT PASSWORD, step 2 of 3: the code, on the same
// animated screen as the sign-up step (templates/verify.html, js/otp.js).
// Every answer here comes from includes/password_reset.php, which keeps it
// identical for an email with no account.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/password_reset.php';
require_once __DIR__ . '/includes/code_screen.php';

if (isLoggedIn()) {
    redirect(home_for_role($_SESSION['role'] ?? ''));
}
$st = reset_state();
if (!$st || !otp_enabled($conn)) {
    redirect('forgot.php');
}

if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');

    if ($action === 'resend') {
        $sent = reset_resend($conn);
        code_screen_reply([
            'result'   => $sent['ok'] ? 'sent' : 'not_sent',
            'good'     => $sent['ok'],
            'message'  => $sent['ok']
                ? __('New code sent.')
                : __('Please wait :seconds seconds before asking for another code.', ['seconds' => $sent['wait']]),
            'wait'     => $sent['wait'],
            'tries'    => OTP_MAX_TRIES,
            'sim_code' => $sent['sim_code'],
        ], 'reset_code.php');
    }

    if ($action === 'verify') {
        $verdict = reset_check($conn, otp_normalize(input($_POST, 'code')));
        if ($verdict['result'] === 'ok') {
            code_screen_reply([
                'result'  => 'ok',
                'good'    => true,
                'message' => __('Code accepted'),
                'detail'  => __('Now choose a new password.'),
                'next'    => 'reset_password.php',
            ], 'reset_code.php', 'reset_password.php');
        }
        [$message, $detail] = code_screen_failure($verdict['result'], $verdict['tries_left']);
        code_screen_reply([
            'result'     => $verdict['result'],
            'good'       => false,
            'message'    => $message,
            'detail'     => $detail,
            'tries_left' => $verdict['tries_left'],
        ], 'reset_code.php');
    }

    code_screen_reply(['result' => 'bad_request', 'message' => __('Something went wrong. Please try again.')], 'reset_code.php');
}

code_screen_render(
    'Enter the code',
    // No number shown: showing the masked phone would tell anyone typing an
    // email whether it has an account.
    raw(e(CODE_CHANNEL === 'email'
        ? __('If that email has a Wagti account, we emailed a 6-digit code to it. Check your email, and the spam folder if it is not there.')
        : __('If that email has a Wagti account, we sent a 6-digit code by text message to the phone number on it.'))),
    'reset_code.php',
    reset_wait($st),
    '',
    'reset_password.php'
);
