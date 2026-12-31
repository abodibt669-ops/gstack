<?php
// ============================================================
//  includes/lastminute.php — last-minute prices.
//
//  An owner turns it on per court (owner dashboard). Then an hour on that
//  court that is still free LAST_MINUTE_MINUTES before it starts costs
//  LAST_MINUTE_PERCENT less: the court-time part of the price, for one
//  person booking that one date (not a weekly booking, a group booking or a
//  company's week). It is the booking page's own price, checked again when
//  the booking is made, and paid with the usual checkout (nothing charges a
//  saved card). Paid for by LAST_MINUTE_PAID_BY: 'owner' (default, the court
//  takes less) or 'wagti' (the court's numbers count the full price).
//
//  Players who turn on "last-minute deals" (My Bookings) get a text when
//  such an hour comes up within NEARBY_KM of their district, for a sport on
//  their card: at most LAST_MINUTE_ALERT_MAX players per hour, each player
//  at most LAST_MINUTE_ALERTS_PER_DAY a day, never twice for one hour. Sent by
//  the timed jobs (tools/run_jobs.php) and the home page.
//  Off until migrations/029_last_minute.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function lastminute_ready(mysqli $conn): bool {
    return schema_ready($conn, '029_last_minute.sql', ['courts.last_minute', 'player_profiles.deal_alerts', 'bookings.last_minute_off', 'last_minute_alerts']);
}

function court_last_minute(mysqli $conn, int $courtId): bool {
    if (!lastminute_ready($conn)) return false;
    $q = $conn->prepare("SELECT last_minute FROM courts WHERE court_id = ?");
    $q->bind_param("i", $courtId);
    $q->execute();
    return (bool)($q->get_result()->fetch_assoc()['last_minute'] ?? 0);
}

// The percent off a booking of this court starting $date $start, or 0.
function lastminute_percent(mysqli $conn, int $courtId, string $date, string $start, ?DateTimeImmutable $now = null): int {
    if (!court_last_minute($conn, $courtId)) return 0;
    $now ??= new DateTimeImmutable();
    $at = new DateTimeImmutable($date . ' ' . clock($start));
    $mins = ($at->getTimestamp() - $now->getTimestamp()) / 60;
    return $mins > 0 && $mins <= LAST_MINUTE_MINUTES ? LAST_MINUTE_PERCENT : 0;
}

// What the last-minute price takes off a court-time price.
function lastminute_off(float $courtPrice, int $percent): float {
    return $percent > 0 ? round($courtPrice * $percent / 100, 2) : 0.0;
}

function lastminute_toggle(mysqli $conn, int $courtId, ?int $ownerId): ?bool {
    $only = $ownerId === null ? '' : 'AND owner_id = ' . (int)$ownerId;     // an integer, or nothing (admin)
    $q = $conn->prepare("UPDATE courts SET last_minute = 1 - last_minute WHERE court_id = ? {$only}");
    $q->bind_param("i", $courtId);
    $q->execute();
    if (!$q->affected_rows) return null;
    $on = court_last_minute($conn, $courtId);
    audit('court.last_minute', ['court' => $courtId, 'on' => $on]);
    return $on;
}

function deal_alerts_on(mysqli $conn, int $userId): bool {
    if (!lastminute_ready($conn)) return false;
    $q = $conn->prepare("SELECT deal_alerts FROM player_profiles WHERE user_id = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    return (bool)($q->get_result()->fetch_assoc()['deal_alerts'] ?? 0);
}

// Turn the player's alerts on or off. '' or why not (no district on the card).
function deal_alerts_set(mysqli $conn, int $userId, bool $on): string {
    $q = $conn->prepare("SELECT district FROM player_profiles WHERE user_id = ?");
    $q->bind_param("i", $userId);
    $q->execute();
    $d = $q->get_result()->fetch_assoc();
    if ($on && empty($d['district'])) return __('Set your district on your player card first, so Wagti knows what is near you.');
    if (!$d) return __('Set your district on your player card first, so Wagti knows what is near you.');
    $v = $on ? 1 : 0;
    $u = $conn->prepare("UPDATE player_profiles SET deal_alerts = ? WHERE user_id = ?");
    $u->bind_param("ii", $v, $userId);
    $u->execute();
    return '';
}

// Free hours on opted-in courts starting within LAST_MINUTE_MINUTES:
// [['court' => row, 'at' => DateTimeImmutable], ...], one per court.
function lastminute_slots(mysqli $conn, ?DateTimeImmutable $now = null): array {
    if (!lastminute_ready($conn)) return [];
    $now ??= new DateTimeImmutable();
    $courts = $conn->query("SELECT court_id, name, sport_type, location, price_per_hour FROM courts
                            WHERE last_minute = 1 AND status = 'available' AND is_published = 1")->fetch_all(MYSQLI_ASSOC);
    if (!$courts) return [];
    $taken = courts_taken($conn, array_column($courts, 'court_id'), $now);
    $zone = new DateTimeZone(date_default_timezone_get());
    $from = $now->getTimestamp() + 60;
    $out = [];
    foreach ($courts as $c) {
        // a start inside the window (the hour itself may run on past it)
        $t = first_free_start($from, $now->getTimestamp() + (LAST_MINUTE_MINUTES + NEXT_SLOT_MINUTES) * 60, NEXT_SLOT_MINUTES, $taken[(int)$c['court_id']] ?? []);
        if ($t === null || $t > $now->getTimestamp() + LAST_MINUTE_MINUTES * 60) continue;
        $at = (new DateTimeImmutable('@' . $t))->setTimezone($zone);
        if (!hours_allow(court_week($conn, (int)$c['court_id']), $at->format('Y-m-d'), $at->format('H:i'), $at->modify('+' . NEXT_SLOT_MINUTES . ' minutes')->format('H:i'))) continue;
        $out[] = ['court' => $c, 'at' => $at];
    }
    return $out;
}

// Text nearby players who asked for it. Returns how many texts went out.
function lastminute_alerts(mysqli $conn, ?DateTimeImmutable $now = null): int {
    if (!lastminute_ready($conn) || LAST_MINUTE_ALERT_MAX <= 0) return 0;
    $now ??= new DateTimeImmutable();
    $sent = 0;
    foreach (lastminute_slots($conn, $now) as ['court' => $c, 'at' => $at]) {
        $district = district_of((string)$c['location']);
        if (!$district) continue;
        $slotAt = $at->format('Y-m-d H:i:00');
        $perDay = LAST_MINUTE_ALERTS_PER_DAY;
        $q = $conn->prepare("SELECT u.user_id, u.phone, p.district FROM player_profiles p JOIN users u ON u.user_id = p.user_id
                             JOIN player_sports s ON s.user_id = p.user_id AND s.sport = ?
                             WHERE p.deal_alerts = 1 AND p.district IS NOT NULL AND u.phone IS NOT NULL AND u.phone <> ''
                               AND (SELECT COUNT(*) FROM last_minute_alerts a WHERE a.user_id = u.user_id AND a.sent_at > NOW() - INTERVAL 1 DAY) < ?
                               AND NOT EXISTS (SELECT 1 FROM last_minute_alerts a WHERE a.user_id = u.user_id AND a.court_id = ? AND a.slot_at = ?)");
        $cid = (int)$c['court_id'];
        $q->bind_param("siis", $c['sport_type'], $perDay, $cid, $slotAt);
        $q->execute();
        $near = array_filter($q->get_result()->fetch_all(MYSQLI_ASSOC), fn($p) => ($km = district_km($district, $p['district'])) !== null && $km <= NEARBY_KM);
        usort($near, fn($a, $b) => district_km($district, $a['district']) <=> district_km($district, $b['district']));
        $price = round(slot_price($conn, $c, $at->format('Y-m-d'), $at->format('H:i'), $at->modify('+' . NEXT_SLOT_MINUTES . ' minutes')->format('H:i')) * (100 - LAST_MINUTE_PERCENT) / 100, 2);
        $vars = ['court' => $c['name'], 'time' => $at->format('H:i'), 'pct' => LAST_MINUTE_PERCENT, 'price' => number_format($price, 0)];
        foreach (array_slice($near, 0, LAST_MINUTE_ALERT_MAX) as $p) {
            $uid = (int)$p['user_id'];
            $ins = $conn->prepare("INSERT IGNORE INTO last_minute_alerts (user_id, court_id, slot_at) VALUES (?, ?, ?)");
            $ins->bind_param("iis", $uid, $cid, $slotAt);
            $ins->execute();
            if (!$ins->affected_rows) continue;
            sms_notify((string)$p['phone'], in_both_langs(fn() => __('Wagti: :court is free at :time, :pct% off (:price SAR for the hour). Book on Wagti.', $vars)));
            $sent++;
        }
    }
    return $sent;
}

// The booking page's note on an opted-in court.
function lastminute_note_html(mysqli $conn, int $courtId): string {
    if (!court_last_minute($conn, $courtId)) return '';
    return '<p class="deal-note">' . e(__('Last-minute price: :pct% off an hour that starts within :mins minutes and is still free.', ['pct' => LAST_MINUTE_PERCENT, 'mins' => LAST_MINUTE_MINUTES])) . '</p>';
}
