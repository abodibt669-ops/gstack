<?php
// ============================================================
//  includes/prices.php — time-based prices.
//
//  A court owner can make some hours cheaper ("quiet hours"): a price per
//  hour for chosen days between two times (owner/prices.php). A booking is
//  priced half-hour by half-hour: each half-hour inside a rule costs that
//  rule's price (the lowest, if two overlap), every other half-hour the
//  court's own price. Rules can only lower the price, never raise it.
//
//  Off until migrations/006_court_prices.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const PRICE_DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];   // date('w') order
const PRICE_DAY_NAMES = ['sun' => 'Sun', 'mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat'];

function prices_ready(mysqli $conn): bool {
    return schema_ready($conn, '006_court_prices.sql', ['court_prices']);
}

// Pure: the price of one slot. $rules: [['days' => 'sun,mon', 'start_time' => '06:00:00',
// 'end_time' => '16:00:00', 'price_per_hour' => '120.00'], ...].
// Past midnight each half hour is on the next day: a booking from Thursday
// 23:00 to 01:00 pays Friday's price after midnight. A rule may run past
// midnight too (Thursday 22:00 to 02:00 is end_time 26:00:00); it then
// covers the first hours of Friday.
function price_for_slot(float $base, array $rules, string $date, string $start, string $end): float {
    $first = (int)date('w', strtotime($date));
    $total = 0.0;
    for ($m = slot_minutes($start); $m < slot_minutes($end); $m += 30) {
        $day = PRICE_DAYS[($first + intdiv($m, 1440)) % 7];
        $eve = PRICE_DAYS[($first + intdiv($m, 1440) + 6) % 7];
        $mm  = $m % 1440;
        // A rule's price replaces the court's price in its hours, cheaper or
        // dearer; where two rules overlap the cheaper one wins.
        $best = null;
        foreach ($rules as $r) {
            $on = explode(',', $r['days']); $a = slot_minutes($r['start_time']); $z = slot_minutes($r['end_time']);
            if ((in_array($day, $on, true) && $a <= $mm && $mm + 30 <= $z)
                || (in_array($eve, $on, true) && $a <= $mm + 1440 && $mm + 1470 <= $z)) {
                $best = min($best ?? PHP_FLOAT_MAX, (float)$r['price_per_hour']);
            }
        }
        $total += ($best ?? $base) / 2;
    }
    return round($total, 2);
}

function court_price_rules(mysqli $conn, int $courtId): array {
    if (!prices_ready($conn)) return [];
    $stmt = $conn->prepare("SELECT price_id, days, start_time, end_time, price_per_hour FROM court_prices WHERE court_id = ? ORDER BY start_time, price_id");
    $stmt->bind_param("i", $courtId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// What a booking of this court costs, quiet hours included.
function slot_price(mysqli $conn, array $court, string $date, string $start, string $end): float {
    return price_for_slot((float)$court['price_per_hour'], court_price_rules($conn, (int)$court['court_id']), $date, $start, $end);
}

// "Sun–Thu" style label for a rule's days, in the page's language.
function price_days_label(string $days): string {
    $set = explode(',', $days);
    if (count($set) === 7) return __('Every day');
    return implode(' · ', array_map(fn($d) => __(PRICE_DAY_NAMES[$d]), array_values(array_intersect(PRICE_DAYS, $set))));
}

// The prices by time of day shown on the booking page, each marked cheaper
// or dearer than the court's own price ($base).
function price_rules_html(array $rules, float $base = 0): string {
    if (!$rules) return '';
    $items = '';
    foreach ($rules as $r) {
        $p = (float)$r['price_per_hour'];
        $tag = $base <= 0 ? '' : ($p < $base ? '<span class="price-tag price-tag-low">' . e(__('Cheaper')) . '</span>'
                                             : ($p > $base ? '<span class="price-tag price-tag-high">' . e(__('Dearer')) . '</span>' : ''));
        $items .= '<li><span>' . e(price_days_label($r['days'])) . ' · <span class="nw">' . e(time_range($r['start_time'], $r['end_time'])) . '</span>' . $tag . '</span> <strong>'
                . e(number_format($p, 0)) . ' ' . e(__('SAR/hr')) . '</strong></li>';
    }
    return '<div class="price-rules"><p class="price-rules-title">' . e(__('Prices by time of day')) . '</p><ul>' . $items . '</ul>'
         . ($base > 0 ? '<p class="court-hours-note">' . e(__('Other hours: :price SAR/hr.', ['price' => number_format($base, 0)])) . '</p>' : '') . '</div>';
}
