<?php
// verify.php — the phone code step (logic). Fills templates/verify.html.
//
// Reached only from register.php / login.php, which park the account in
// $_SESSION['verify_user_id'] without logging it in. Two POST actions:
//   verify   check the code typed; a right one logs the customer in
//   resend   send a new code, if the limits in includes/otp.php allow
// The animated screen (js/otp.js) posts with ajax=1 and gets JSON back; with
// scripts off the same form posts normally and the page redirects back.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/otp.php';
require_once __DIR__ . '/includes/code_screen.php';

if (isLoggedIn()) {
    redirect(home_for_role($_SESSION['role'] ?? ''));
}
$userId = (int)($_SESSION['verify_user_id'] ?? 0);
if ($userId <= 0 || !otp_enabled($conn)) {
    redirect('login.php');
}

$stmt = $conn->prepare("SELECT user_id, full_name, email, phone, role, phone_verified_at, " . otp_email_col() . " AS email_verified_at FROM users WHERE user_id = ?");
$stmt->bind_param("i", $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
if (!$user) {
    unset($_SESSION['verify_user_id']);
    redirect('login.php');
}

// Already confirmed (a second tab finished first): nothing left to prove.
if (!otp_unconfirmed($user)) {
    loginUser($user);
    redirect(after_login($user['role']));
}

if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');

    if ($action === 'resend') {
        $sent = otp_send($conn, $userId, (string)$user['phone']);
        audit('phone.code_resend', ['account' => $userId, 'sent' => $sent['ok'], 'reason' => $sent['reason']]);
        $msg = match ($sent['reason']) {
            null          => __('New code sent.'),
            'cooldown'    => __('Please wait :seconds seconds before asking for another code.', ['seconds' => $sent['wait']]),
            'limit'       => __('Too many codes sent. Please try again in an hour.'),
            default       => __('We could not send a code right now. Please try again.'),
        };
        code_screen_reply([
            'result'   => $sent['ok'] ? 'sent' : 'not_sent',
            'good'     => $sent['ok'],
            'message'  => $msg,
            'wait'     => $sent['wait'],
            'tries'    => OTP_MAX_TRIES,
            'sim_code' => $sent['ok'] ? ($_SESSION['otp_sim_code'] ?? null) : null,
        ], 'verify.php');
    }

    if ($action === 'verify') {
        $verdict = otp_verify($conn, $userId, otp_normalize(input($_POST, 'code')));
        $left    = $verdict['tries_left'];

        if ($verdict['result'] !== 'malformed') {
            audit('phone.code_' . $verdict['result'], ['account' => $userId, 'tries_left' => $verdict['tries_left']]);
        }
        if ($verdict['result'] === 'ok') {
            loginUser($user);
            $next = after_login($user['role']);
            code_screen_reply([
                'result'  => 'ok',
                'good'    => true,
                'message' => __('Verified'),
                'detail'  => $verdict['channel'] === 'email'
                    ? __('Your email is confirmed. Welcome to Wagti!')
                    : __('Your number is confirmed. Welcome to Wagti!'),
                'next'    => $next,
            ], 'verify.php', $next);
        }

        [$message, $detail] = code_screen_failure($verdict['result'], $left);
        code_screen_reply([
            'result'     => $verdict['result'],
            'good'       => false,
            'message'    => $message,
            'detail'     => $detail,
            'tries_left' => $left,
        ], 'verify.php');
    }

    code_screen_reply(['result' => 'bad_request', 'message' => __('Something went wrong. Please try again.')], 'verify.php');
}

$latest = otp_latest($conn, $userId);

// Say so up front when there is no code worth typing (none sent because a
// limit was hit, or the last one expired or ran out of tries).
$live = $latest && $latest['used_at'] === null && (int)$latest['is_expired'] === 0
     && (int)$latest['attempts'] < OTP_MAX_TRIES;

code_screen_render(
    'Enter the code',
    CODE_CHANNEL === 'email'
        ? raw(e(__('We emailed a 6-digit code to')) . ' <bdi class="otp-phone" dir="ltr">' . e(mail_mask((string)$user['email'])) . '</bdi>. '
              . e(__('Check your email, and the spam folder if it is not there.')))
        : raw(e(__('We sent a 6-digit code to')) . ' <bdi class="otp-phone" dir="ltr">'
              . e(otp_mask_phone((string)$user['phone'])) . '</bdi>'),
    'verify.php',
    otp_resend_wait($latest),
    $live ? '' : __('No code is waiting. Send a new code.'),
    home_for_role($user['role'])
);
