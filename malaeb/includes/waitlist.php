<?php
// ============================================================
//  includes/waitlist.php — the waiting list (قائمة انتظار).
//
//  A customer who finds a time already booked can wait for it. The moment
//  it frees up (someone cancels, an unpaid hold runs out, a group booking is
//  not paid in time), everyone waiting for that time gets a text and a note
//  at the top of every page, and whoever books it first has it. Nothing is
//  held for them: holding it would keep the court empty while one person
//  makes up their mind.
//
//  waitlist_sweep() is what notices. It runs right after each cancellation
//  (for that court and day) and on the booking pages (for everything), so
//  holds that simply ran out are noticed too; tools/run_jobs.php can run it
//  on a schedule as well.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// Join the list for one time. Returns added, exists, limit, past, hours or free.
function waitlist_join(mysqli $conn, int $userId, int $courtId, string $date, string $start, string $end): string {
    if (slot_at($date, $start) <= new DateTimeImmutable()) return 'past';
    // Taken by a booking or closed by the owner: worth waiting for (an owner
    // can open a closed time again). Free: book it now. Outside the opening
    // hours: nothing to wait for.
    $clash = slot_clash($conn, $courtId, $date, $start, $end);
    if ($clash === '') return 'free';
    if ($clash === 'hours') return 'hours';

    $mine = $conn->prepare(
        "SELECT COUNT(*) AS n FROM waitlist
         WHERE user_id = ? AND status IN ('waiting', 'notified') AND TIMESTAMP(booking_date, start_time) > NOW()"
    );
    $mine->bind_param("i", $userId);
    $mine->execute();
    $active = (int)$mine->get_result()->fetch_assoc()['n'];

    $same = $conn->prepare(
        "SELECT status FROM waitlist WHERE user_id = ? AND court_id = ? AND booking_date = ? AND start_time = ? AND end_time = ?"
    );
    $same->bind_param("iisss", $userId, $courtId, $date, $start, $end);
    $same->execute();
    $was = $same->get_result()->fetch_assoc()['status'] ?? null;
    if ($was === 'waiting' || $was === 'notified') return 'exists';
    if ($active >= WAITLIST_MAX_ACTIVE) return 'limit';

    $ins = $conn->prepare(
        "INSERT INTO waitlist (user_id, court_id, booking_date, start_time, end_time) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = 'waiting', notified_at = NULL, created_at = NOW()"
    );
    $ins->bind_param("iisss", $userId, $courtId, $date, $start, $end);
    $ins->execute();
    audit('waitlist.joined', ['court' => $courtId, 'date' => $date, 'start' => $start]);
    return 'added';
}

function waitlist_remove(mysqli $conn, int $userId, int $waitId): bool {
    $stmt = $conn->prepare("UPDATE waitlist SET status = 'removed' WHERE wait_id = ? AND user_id = ? AND status <> 'removed'");
    $stmt->bind_param("ii", $waitId, $userId);
    $stmt->execute();
    return $stmt->affected_rows > 0;
}

// They booked it: their entries for that court and time are done.
function waitlist_booked(mysqli $conn, int $userId, int $courtId, string $date, string $start, string $end): void {
    $stmt = $conn->prepare(
        "UPDATE waitlist SET status = 'removed'
         WHERE user_id = ? AND court_id = ? AND " . slot_overlap_sql() . " AND status <> 'removed'"
    );
    $stmt->bind_param("iissss", $userId, $courtId, ...slot_overlap_binds($date, $start, $end));
    $stmt->execute();
}

// For a waitlist row w: is its time taken by a booking, or closed by the owner?
// (Across midnight too: a booking from the evening before can run into it.)
function waitlist_taken_sql(): string {
    global $conn;
    $closed = $conn instanceof mysqli && closures_ready($conn)
        ? " OR EXISTS (SELECT 1 FROM court_closures cc WHERE cc.court_id = w.court_id AND " . slot_overlap_rows('cc', 'closed_date', 'w', 'booking_date') . ")"
        : '';
    return "(EXISTS (SELECT 1 FROM bookings b
                    WHERE b.court_id = w.court_id AND " . slot_overlap_rows('b', 'booking_date', 'w', 'booking_date') . " AND " . slot_busy('b') . ")" . $closed . ")";
}

// Tell everyone whose time has come free, and put back on "waiting" anyone
// whose free time was taken again before they booked it (so the next free-up
// tells them again). With a court and day, only those; without, all.
function waitlist_sweep(mysqli $conn, ?int $courtId = null, ?string $date = null): int {
    if (!groups_ready($conn)) return 0;
    $courtId ??= 0;
    // A day's change can free a time from the evening before to the night after.
    [$from, $to] = $date === null ? ['1000-01-01', '9999-12-31']
        : [(new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d'), (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')];

    $again = $conn->prepare(
        "UPDATE waitlist w SET w.status = 'waiting'
         WHERE w.status = 'notified' AND (? = 0 OR w.court_id = ?) AND w.booking_date BETWEEN ? AND ? AND " . waitlist_taken_sql()
    );
    $again->bind_param("iiss", $courtId, $courtId, $from, $to);
    $again->execute();

    $free = $conn->prepare(
        "SELECT w.wait_id, w.court_id, w.booking_date, w.start_time, w.end_time, u.phone, c.name AS court_name
         FROM waitlist w JOIN users u ON u.user_id = w.user_id JOIN courts c ON c.court_id = w.court_id
         WHERE w.status = 'waiting' AND (? = 0 OR w.court_id = ?) AND w.booking_date BETWEEN ? AND ?
           AND TIMESTAMP(w.booking_date, w.start_time) > NOW()
           AND c.status = 'available' AND c.is_published = 1
           AND NOT " . waitlist_taken_sql() . "
         LIMIT 200"
    );
    $free->bind_param("iiss", $courtId, $courtId, $from, $to);
    $free->execute();
    $told = 0;
    foreach ($free->get_result()->fetch_all(MYSQLI_ASSOC) as $w) {
        // A time the owner's opening hours no longer cover is not free to book.
        if (!hours_allow(court_week($conn, (int)$w['court_id']), $w['booking_date'], $w['start_time'], $w['end_time'])) continue;
        $mark = $conn->prepare("UPDATE waitlist SET status = 'notified', notified_at = NOW() WHERE wait_id = ? AND status = 'waiting'");
        $mark->bind_param("i", $w['wait_id']);
        $mark->execute();
        if (!$mark->affected_rows) continue;
        $vars = ['court' => $w['court_name'], 'when' => $w['booking_date'] . ' ' . clock($w['start_time']) . '-' . clock($w['end_time'])];
        sms_notify((string)$w['phone'], in_both_langs(fn() =>
            __('Wagti: the time you were waiting for is free: :court, :when. Book it before someone else does.', $vars)));
        audit('waitlist.notified', ['wait' => (int)$w['wait_id'], 'court' => (int)$w['court_id']]);
        $told++;
    }
    return $told;
}

// This customer's list, newest times first, with whether each is free now.
function waitlist_for_user(mysqli $conn, int $userId, bool $onlyFree = false): array {
    if (!groups_ready($conn)) return [];
    $stmt = $conn->prepare(
        "SELECT w.wait_id, w.court_id, w.booking_date, w.start_time, w.end_time, w.status,
                c.name AS court_name, c.sport_type
         FROM waitlist w JOIN courts c ON c.court_id = w.court_id
         WHERE w.user_id = ? AND w.status IN ('waiting', 'notified')
           AND TIMESTAMP(w.booking_date, w.start_time) > NOW()
         ORDER BY w.booking_date, w.start_time"
    );
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    return $onlyFree ? array_values(array_filter($rows, fn($r) => $r['status'] === 'notified')) : $rows;
}

// Booking page address for a waited-for time, with the form filled in.
function waitlist_book_url(array $w, string $base = ''): string {
    return $base . 'booking.php?' . http_build_query([
        'court_id' => (int)$w['court_id'], 'date' => $w['booking_date'],
        'start' => clock($w['start_time']), 'end' => clock($w['end_time']),
    ]);
}

// The note at the top of every page while a waited-for time is free.
function waitlist_notice_html(mysqli $conn, string $base): string {
    $free = waitlist_for_user($conn, (int)$_SESSION['user_id'], true);
    if (!$free) return '';
    $items = '';
    foreach ($free as $w) {
        $items .= view('partials/waitlist_notice_item.html', [
            'court' => $w['court_name'],
            'date'  => $w['booking_date'],
            'time'  => time_range($w['start_time'], $w['end_time']),
            'url'   => waitlist_book_url($w, $base),
        ])->html;
    }
    return view('partials/waitlist_notice.html', ['items' => raw($items)])->html;
}
