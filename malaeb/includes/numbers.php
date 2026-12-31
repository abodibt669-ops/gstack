<?php
// ============================================================
//  includes/numbers.php — the court owner's numbers (owner/numbers.php):
//  hours booked this week, the times that are usually empty, and income.
//
//  A week runs Sunday to Saturday. "Usually empty": a half hour that was
//  booked in fewer than NUMBERS_EMPTY_PERCENT of the last NUMBERS_WEEKS full
//  weeks, looked at between NUMBERS_DAY_FROM and NUMBERS_DAY_TO o'clock.
//  Income is the price of confirmed bookings (court time and extras) by the
//  date played. Cancelled bookings, and what is kept of a late cancel, are
//  not counted. Needs no migration of its own.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// Sunday of the week $day is in, and the Saturday after.
function numbers_week(DateTimeImmutable $day): array {
    $sun = $day->setTime(0, 0)->modify('-' . (int)$day->format('w') . ' days');
    return [$sun, $sun->modify('+6 days')];
}

// Half hours booked in too few of the past weeks, merged into ranges, per
// weekday: [0 => [[360, 960], ...], ...] (minutes from midnight; 0 = Sunday).
// $counts[weekday][minute] = in how many of the $weeks weeks it was booked.
function numbers_empty_ranges(array $counts, int $weeks, int $fromHour, int $toHour, int $pct): array {
    $out = [];
    for ($d = 0; $d < 7; $d++) {
        $ranges = [];
        for ($m = $fromHour * 60; $m < $toHour * 60; $m += 30) {
            // Past midnight (NUMBERS_DAY_TO over 24): the early hours of the next weekday.
            $n = $m < 1440 ? ($counts[$d][$m] ?? 0) : ($counts[($d + 1) % 7][$m - 1440] ?? 0);
            $empty = ($n * 100) < $pct * $weeks;
            if (!$empty) continue;
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] === $m) $ranges[$last][1] = $m + 30;
            else $ranges[] = [$m, $m + 30];
        }
        $out[$d] = $ranges;
    }
    return $out;
}

function numbers_clock(int $minutes): string {
    $minutes %= 1440;                      // 25:00 reads 01:00
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

// The owner's courts ($ownerId 0 = every court, for an admin).
function numbers_courts(mysqli $conn, int $ownerId): array {
    $s = $conn->prepare($ownerId
        ? "SELECT court_id, name FROM courts WHERE owner_id = ? ORDER BY name"
        : "SELECT court_id, name FROM courts WHERE court_id > ? ORDER BY name");
    $s->bind_param("i", $ownerId);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Confirmed bookings on one court between two dates (inclusive).
function numbers_bookings(mysqli $conn, int $courtId, string $from, string $to): array {
    // The last-minute price's cut (migration 029), when Wagti carries it: the court is owed it.
    $lmCol = function_exists('lastminute_ready') && lastminute_ready($conn) ? 'last_minute_off' : '0 AS last_minute_off';   // one of two fixed strings
    $s = $conn->prepare("SELECT booking_id, booking_date, start_time, end_time, total_price, {$lmCol} FROM bookings
                         WHERE court_id = ? AND status = 'confirmed' AND booking_date BETWEEN ? AND ?");
    $s->bind_param("iss", $courtId, $from, $to);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

function numbers_hours(array $bookings): float {
    return array_sum(array_map(fn($b) => slot_hours(substr($b['start_time'], 0, 5), substr($b['end_time'], 0, 5)), $bookings));
}

// Income from these bookings: [court time, extras], in halalas. A coach's fee
// (includes/coaches.php) is the coach's, not the court's: left out.
function numbers_income(mysqli $conn, array $bookings): array {
    $all = 0; $extras = 0; $coach = 0;
    foreach ($bookings as $b) {
        $all += payment_amount_halalas($b['total_price']);
        if (LAST_MINUTE_PAID_BY === 'wagti' && !empty($b['last_minute_off'])) $all += payment_amount_halalas($b['last_minute_off']);
        if (extras_ready($conn)) $extras += booking_extras_halalas($conn, (int)$b['booking_id']);
        if (($c = coach_for_booking($conn, (int)$b['booking_id'])) !== null) $coach += payment_amount_halalas($c['fee']);
    }
    return [$all - $extras - $coach, $extras];
}

// How often each weekday's half hours were booked in these bookings. After
// midnight a half hour counts on the next weekday (Thursday 23:00 to 01:00
// is Thursday 23:00-24:00 and Friday 00:00-01:00).
function numbers_counts(array $bookings): array {
    $counts = [];
    foreach ($bookings as $b) {
        $d = (int)(new DateTimeImmutable($b['booking_date']))->format('w');
        for ($m = slot_minutes($b['start_time']); $m < slot_minutes($b['end_time']); $m += 30) {
            $day = ($d + intdiv($m, 1440)) % 7; $mm = $m % 1440;
            $counts[$day][$mm] = ($counts[$day][$mm] ?? 0) + 1;
        }
    }
    return $counts;
}

// A number of hours as "12" or "7.5".
function numbers_h(float $h): string {
    return rtrim(rtrim(number_format($h, 1), '0'), '.');
}
