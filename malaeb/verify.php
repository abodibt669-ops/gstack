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

if (isLoggedIn()) {
    redirect(home_for_role($_SESSION['role'] ?? ''));
}
$userId = (int)($_SESSION['verify_user_id'] ?? 0);
if ($userId <= 0 || !otp_enabled($conn)) {
    redirect('login.php');
}

$stmt = $conn->prepare("SELECT user_id, full_name, phone, role, phone_verified_at FROM users WHERE user_id = ?");
$stmt->bind_param("i", $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
if (!$user) {
    unset($_SESSION['verify_user_id']);
    redirect('login.php');
}

// Already confirmed (a second tab finished first): nothing left to prove.
if ($user['phone_verified_at'] !== null) {
    loginUser($user);
    redirect(home_for_role($user['role']));
}

$ajax = ($_POST['ajax'] ?? '') === '1';

// One exit for both kinds of POST: JSON for the animated screen, a flash
// message and a redirect for the plain form (so a refresh never re-posts).
function verify_reply(bool $ajax, array $payload, string $next = 'verify.php'): never {
    if ($ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($payload['message'])) {
        flash(!empty($payload['good']) ? 'success' : 'error',
              trim($payload['message'] . ' ' . ($payload['detail'] ?? '')));
    }
    redirect($next);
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
        verify_reply($ajax, [
            'result'   => $sent['ok'] ? 'sent' : 'not_sent',
            'good'     => $sent['ok'],
            'message'  => $msg,
            'wait'     => $sent['wait'],
            'tries'    => OTP_MAX_TRIES,
            'sim_code' => $sent['ok'] ? ($_SESSION['otp_sim_code'] ?? null) : null,
        ]);
    }

    if ($action === 'verify') {
        $verdict = otp_verify($conn, $userId, otp_normalize(input($_POST, 'code')));
        $left    = $verdict['tries_left'];

        if ($verdict['result'] !== 'malformed') {
            audit('phone.code_' . $verdict['result'], ['account' => $userId, 'tries_left' => $verdict['tries_left']]);
        }
        if ($verdict['result'] === 'ok') {
            loginUser($user);
            $next = home_for_role($user['role']);
            verify_reply($ajax, [
                'result'  => 'ok',
                'good'    => true,
                'message' => __('Verified'),
                'detail'  => __('Your number is confirmed. Welcome to Wagti!'),
                'next'    => $next,
            ], $next);
        }

        [$message, $detail] = match ($verdict['result']) {
            'wrong'     => [__('Not a match'), $left > 0
                               ? __('Tries left: :count', ['count' => $left])
                               : __('No tries left. Send a new code.')],
            'malformed' => [__('Enter all 6 digits.'), ''],
            'expired'   => [__('This code has expired.'), __('Send a new code.')],
            'spent'     => [__('No tries left.'), __('Send a new code.')],
            default     => [__('No code is waiting.'), __('Send a new code.')],
        };
        verify_reply($ajax, [
            'result'     => $verdict['result'],
            'good'       => false,
            'message'    => $message,
            'detail'     => $detail,
            'tries_left' => $left,
        ]);
    }

    verify_reply($ajax, ['result' => 'bad_request', 'message' => __('Something went wrong. Please try again.')]);
}

$latest = otp_latest($conn, $userId);
$wait   = otp_resend_wait($latest);
$sim    = $_SESSION['otp_sim_code'] ?? '';

// Say so up front when there is no code worth typing (none sent because a
// limit was hit, or the last one expired or ran out of tries).
$live = $latest && $latest['used_at'] === null && (int)$latest['is_expired'] === 0
     && (int)$latest['attempts'] < OTP_MAX_TRIES;

$content = view('verify.html', [
    'alerts'      => take_flash(),
    'status'      => $live ? '' : __('No code is waiting. Send a new code.'),
    'phone'       => otp_mask_phone((string)$user['phone']),
    'csrf'        => csrf_field(),
    'wait'        => $wait,
    'wait_label'  => sprintf('%d:%02d', intdiv($wait, 60), $wait % 60),
    // Always there in test mode (hidden while there is no code), so a code
    // sent from the screen later can be filled in without a reload.
    'sim_note'    => SMS_MODE === 'simulate'
        ? view('partials/otp_sim_note.html', ['code' => $sim, 'hidden' => raw($sim === '' ? ' hidden' : '')])
        : raw(''),
]);
render_page('Enter the code', $content);
