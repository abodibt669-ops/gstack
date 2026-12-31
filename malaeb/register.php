<?php
// register.php — REGISTER (logic). Fills templates/register.html.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/otp.php';
require_once __DIR__ . '/includes/throttle.php';

$error = '';
$name = $email = $phone = '';
// Came with a friend's invite link (includes/referrals.php): kept until the account is made.
if (isset($_GET['ref'])) referral_remember(strtoupper(input($_GET, 'ref')));

if (isPost()) {
    csrf_check();
    $name  = input($_POST, 'full_name');
    $email = input($_POST, 'email');
    $phone = input($_POST, 'phone');
    $pass  = $_POST['password'] ?? '';

    // The form asks the browser to check these too, but the browser is not the
    // one we have to convince — anyone can post to this page directly.
    if (!valid_name($name)) {
        $error = __("Please enter your full name (2-100 characters).");
    } elseif (!valid_email($email)) {
        $error = __("Please enter a valid email address.");
    } elseif (!valid_phone($phone)) {
        $error = __("Please enter a Saudi mobile number in the form 05XXXXXXXX.");
    } elseif (password_problem($pass) !== '') {
        $error = password_problem($pass);
    } elseif (signups_blocked($conn)) {
        $error = __('Too many new accounts from this connection. Please try again in an hour.');
        audit('account.signup_blocked');
    } else {
        $hash = password_hash($pass, PASSWORD_DEFAULT, PASSWORD_OPTIONS);
        if (signup_ip_ready($conn)) {
            // Recorded so the per-connection sign-up limit can count it.
            $ip  = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
            $ins = $conn->prepare("INSERT INTO users (full_name, email, password, phone, created_ip) VALUES (?, ?, ?, ?, ?)");
            $ins->bind_param("sssss", $name, $email, $hash, $phone, $ip);
        } else {
            $ins = $conn->prepare("INSERT INTO users (full_name, email, password, phone) VALUES (?, ?, ?, ?)");
            $ins->bind_param("ssss", $name, $email, $hash, $phone);
        }

        try {
            // Let the UNIQUE index on email decide, instead of checking first
            // and inserting after. Between those two steps another signup can
            // take the address, and the old code would then hit a raw SQL error.
            $ins->execute();
            audit('account.created', ['account' => (int)$ins->insert_id]);
            referral_attach($conn, (int)$ins->insert_id);

            // The account exists, but they are not logged in until they type
            // the code sent to the number they gave (verify.php). With the
            // code step off (see config/sms.php) they go straight in.
            if (otp_enabled($conn)) {
                otp_begin($conn, (int)$ins->insert_id, $phone);
                redirect('verify.php');
            }
            loginUser([
                'user_id'   => $ins->insert_id,
                'full_name' => $name,
                'role'      => 'customer',
            ]);
            redirect(after_login('customer'));
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) {   // duplicate entry
                $error = __("This email is already registered. Try logging in.");
            } else {
                throw $e;
            }
        }
    }
}

$content = view('register.html', [
    'alerts'    => $error ? alert_error($error) : '',
    'full_name' => $name,
    'email'     => $email,
    'phone'     => $phone,
    'csrf'      => csrf_field(),
]);
render_page('Register', $content);
