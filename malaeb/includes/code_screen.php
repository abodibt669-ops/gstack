<?php
// ============================================================
//  includes/code_screen.php — the animated code screen, shared by the
//  sign-up step (verify.php) and the password reset (reset_code.php).
//
//  Both pages render templates/verify.html, take the same two POST actions
//  (verify, resend) and answer them the same way: JSON for js/otp.js
//  (ajax=1), or a flash message and a redirect for the plain form.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// One exit for both kinds of POST. $back is the page itself (where the plain
// form returns); $next is where a success goes.
function code_screen_reply(array $payload, string $back, ?string $next = null): never {
    if (($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($payload['message'])) {
        flash(!empty($payload['good']) ? 'success' : 'error',
              trim($payload['message'] . ' ' . ($payload['detail'] ?? '')));
    }
    redirect($next ?? $back);
}

// What the screen says when a code is not accepted: [message, detail].
function code_screen_failure(string $result, int $triesLeft): array {
    return match ($result) {
        'wrong'     => [__('Not a match'), $triesLeft > 0
                           ? __('Tries left: :count', ['count' => $triesLeft])
                           : __('No tries left. Send a new code.')],
        'malformed' => [__('Enter all 6 digits.'), ''],
        'expired'   => [__('This code has expired.'), __('Send a new code.')],
        'spent'     => [__('No tries left.'), __('Send a new code.')],
        default     => [__('No code is waiting.'), __('Send a new code.')],
    };
}

// Render the screen. $intro is the line under the title (already escaped
// HTML), $action the page the forms post to, $wait the seconds before a
// new code may be asked for.
function code_screen_render(string $title, Html $intro, string $action, int $wait,
                            string $status = '', string $continue = 'courts.php'): void {
    $sim = $_SESSION['otp_sim_code'] ?? '';
    $content = view('verify.html', [
        'intro'         => $intro,
        'action'        => $action,
        'continue_href' => $continue,
        'alerts'        => take_flash(),
        'status'        => $status,
        'csrf'          => csrf_field(),
        'wait'          => $wait,
        // Always there in test mode (hidden while there is no code), so a code
        // sent from the screen later can be filled in without a reload.
        'sim_note'      => CODES_SIMULATED
            ? view('partials/otp_sim_note.html', ['code' => $sim, 'hidden' => raw($sim === '' ? ' hidden' : ''),
                   'what' => CODE_CHANNEL === 'email' ? __('No email was sent. Your code is') : __('No text message was sent. Your code is')])
            : raw(''),
    ]);
    render_page($title, $content);
}
