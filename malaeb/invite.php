<?php
// invite.php — invite a friend (includes/referrals.php): your link, how it
// works, and how many friends joined with it.
require_once __DIR__ . '/bootstrap.php';
requireLogin();

if (!referrals_ready($conn)) {
    flash('error', __('Inviting friends is not switched on yet on this server.'));
    redirect('index.php');
}
$me = (int)$_SESSION['user_id'];
referrals_settle($conn);
[$joined, $played] = referral_stats($conn, $me);
$waiting = referral_credit_waiting($conn, $me);

render_page('Invite a friend', view('invite.html', [
    'link'    => referral_link(ref_code_for($conn, $me)),
    'how'     => __('Send your link to a friend who is new to Wagti. When they have played their first paid booking, you both get :sar SAR off a booking, usable for :days days.',
                    ['sar' => REFERRAL_CREDIT_SAR, 'days' => REFERRAL_CREDIT_DAYS]),
    'rules'   => __('Up to :max friends. The credit takes at most :pct% off one booking and comes off at the checkout by itself.',
                    ['max' => REFERRAL_MAX_FRIENDS, 'pct' => REFERRAL_MAX_PERCENT]),
    'joined'  => $joined,
    'played'  => $played,
    'credit'  => halalas_label($waiting),
    'share'   => 'https://wa.me/?text=' . rawurlencode(__('Book a court with me on Wagti:') . ' ' . referral_link(ref_code_for($conn, $me))),
]));
