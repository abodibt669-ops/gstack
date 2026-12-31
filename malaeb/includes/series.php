<?php
// ============================================================
//  includes/series.php — the fixed weekly booking (الحجز الثابت).
//
//  The customer books once, "every week for N weeks": one pending booking
//  per week is saved, all pointing at one booking_series row, and the whole
//  series is paid in one go (series_pay.php -> series_callback.php). Each
//  week is then an ordinary booking: it shows in My Bookings, can be moved
//  or cancelled on its own, and "Stop" cancels every week still to come.
//  When the last week comes near, "Continue" books the next N weeks.
//
//  A week whose time is already taken is either refused (the customer sees
//  which) or skipped, if they ask. Off until migrations/007 has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function series_ready(mysqli $conn): bool {
    return schema_ready($conn, '007_weekly_bookings.sql', ['booking_series', 'bookings.series_id']);
}

// Pure: the dates of N weeks from the first one, stopping at the last date
// that can be booked at all.
function series_dates(string $first, int $weeks, string $lastAllowed): array {
    $out = [];
    $d = new DateTimeImmutable($first);
    for ($i = 0; $i < $weeks; $i++, $d = $d->modify('+7 days')) {
        if ($d->format('Y-m-d') > $lastAllowed) break;
        $out[] = $d->format('Y-m-d');
    }
    return $out;
}

// The week choices offered on the booking page.
function series_week_choices(): array {
    return array_values(array_unique(array_filter([4, 8, 12, WEEKLY_MAX_WEEKS], fn($n) => $n >= 2 && $n <= WEEKLY_MAX_WEEKS)));
}

function series_find(mysqli $conn, int $seriesId, int $userId): ?array {
    $stmt = $conn->prepare(
        "SELECT s.*, c.name AS court_name, c.sport_type,
                s.created_at <= NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE AS lapsed
         FROM booking_series s JOIN courts c ON c.court_id = s.court_id
         WHERE s.series_id = ? AND s.user_id = ?"
    );
    $stmt->bind_param("ii", $seriesId, $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// What one unpaid hold is, for the "how many unpaid holds" limit: a weekly
// booking's weeks count as one hold, not one per week.
function series_hold_key(): string {
    global $conn;
    return ($conn instanceof mysqli && series_ready($conn)) ? 'COALESCE(series_id, -booking_id)' : 'booking_id';
}

// The series column for a SELECT on bookings, or NULL before migration 007.
function series_col(string $alias): string {
    global $conn;
    return ($conn instanceof mysqli && series_ready($conn)) ? $alias . '.series_id' : 'NULL';
}

// Cancel the weeks still to come. Returns how many.
function series_stop(mysqli $conn, int $seriesId, int $userId, string $status = 'stopped'): int {
    $stmt = $conn->prepare(
        "UPDATE bookings SET status = 'cancelled'
         WHERE series_id = ? AND user_id = ? AND status IN ('confirmed', 'pending')
           AND TIMESTAMP(booking_date, start_time) > NOW()"
    );
    $stmt->bind_param("ii", $seriesId, $userId);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $s = $conn->prepare("UPDATE booking_series SET status = ? WHERE series_id = ? AND user_id = ?");
    $s->bind_param("sii", $status, $seriesId, $userId);
    $s->execute();
    return $n;
}
