<?php
// admin/bookings.php — ALL BOOKINGS (logic). Fills templates/admin/bookings.html.
require_once __DIR__ . '/../bootstrap.php';
requireAdmin('../');

// Cancel and delete were links (bookings.php?delete=12). A link is something a
// browser can be made to follow from anywhere, so an admin who was logged in
// and visited the wrong page could delete records without ever clicking. Both
// are POST with a token now.
if (isPost()) {
    csrf_check();
    $action = input($_POST, 'action');
    $bid    = (int)($_POST['booking_id'] ?? 0);

    if ($action === 'court_cancel' && refunds_ready($conn)) {
        court_cancel_post($conn, 0);
    } elseif ($action === 'cancel') {
        $stmt = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ? AND status = 'confirmed'");
        $stmt->bind_param("i", $bid);
        $stmt->execute();
        if ($stmt->affected_rows) audit('admin.booking_cancelled', ['booking' => $bid]);
        // A group's players hear it from the site, not by surprise at the court.
        if ($stmt->affected_rows && groups_ready($conn) && ($grp = group_find($conn, 'booking', $bid))) {
            group_tell($conn, $grp, 'called_off');
        }
        $stmt->affected_rows
            ? flash('success', __("Booking cancelled."))
            : flash('error', __("That booking was not cancelled. It may already be cancelled."));
    } elseif ($action === 'delete') {
        $stmt = $conn->prepare("DELETE FROM bookings WHERE booking_id = ?");
        $stmt->bind_param("i", $bid);
        $stmt->execute();
        if ($stmt->affected_rows) audit('admin.booking_deleted', ['booking' => $bid]);
        $stmt->affected_rows
            ? flash('success', __("Booking deleted."))
            : flash('error', __("That booking no longer exists."));
    }
    if (groups_ready($conn)) waitlist_sweep($conn);   // a freed time reaches whoever waits for it
    redirect('bookings.php');
}

$refunds = refunds_ready($conn);
$data = $conn->query(
    "SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status,
            TIMESTAMP(b.booking_date, b.end_time) <= NOW() AS ended,
            " . group_flag_sql('b') . " AS is_group,
            u.full_name, c.name AS court_name
     FROM bookings b
     JOIN users u  ON u.user_id  = b.user_id
     JOIN courts c ON c.court_id = b.court_id
     ORDER BY b.booking_date DESC, b.start_time"
);

$rows = '';
while ($b = $data->fetch_assoc()) {
    $actions = '<div class="row-actions">';
    if ($refunds && in_array($b['status'], ['confirmed', 'pending'], true) && (int)$b['ended'] === 0
        && ($b['status'] === 'confirmed' || (int)$b['is_group'] === 1)) {
        $actions .= court_cancel_form('bookings.php', (int)$b['booking_id']);
    } elseif ($b['status'] === 'confirmed') {
        $actions .= post_button('bookings.php', ['action' => 'cancel', 'booking_id' => $b['booking_id']],
                      __('Cancel'), 'btn btn-dark btn-sm', __('Cancel this booking?'))->html;
    }
    $actions .= post_button('bookings.php', ['action' => 'delete', 'booking_id' => $b['booking_id']],
                  __('Delete'), 'btn btn-danger btn-sm', __('Permanently delete this record?'))->html;
    $actions .= '</div>';

    $rows .= view('partials/admin_booking_row.html', [
        'id'           => $b['booking_id'],
        'customer'     => $b['full_name'],
        'court_name'   => $b['court_name'],
        'date'         => $b['booking_date'],
        'time'         => time_range($b['start_time'], $b['end_time']),
        'total'        => number_format((float)$b['total_price'], 2),
        'status_class' => $b['status'],
        'status'       => __(ucfirst($b['status'])),
        'actions'      => raw($actions),
    ])->html;
}

$content = view('admin/bookings.html', [
    'alerts' => take_flash(),
    'rows'   => raw($rows),
]);

render_page('All bookings', $content, '../');
