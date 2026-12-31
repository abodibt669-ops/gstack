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
function price_for_slot(float $base, array $rules, string $date, string $start, string $end): float {
    $day = PRICE_DAYS[(int)date('w', strtotime($date))];
    $toMin = fn(string $t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3, 2);
    $total = 0.0;
    for ($m = $toMin($start); $m < $toMin($end); $m += 30) {
        $rate = $base;
        foreach ($rules as $r) {
            if (in_array($day, explode(',', $r['days']), true)
                && $toMin($r['start_time']) <= $m && $m + 30 <= $toMin($r['end_time'])) {
                $rate = min($rate, (float)$r['price_per_hour']);
            }
        }
        $total += $rate / 2;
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

// The list of cheaper hours shown on the booking page.
function price_rules_html(array $rules): string {
    if (!$rules) return '';
    $items = '';
    foreach ($rules as $r) {
        $items .= '<li><span>' . e(price_days_label($r['days'])) . ' · <span class="nw">' . e(time_range($r['start_time'], $r['end_time'])) . '</span></span> <strong>'
                . e(number_format((float)$r['price_per_hour'], 0)) . ' ' . e(__('SAR/hr')) . '</strong></li>';
    }
    return '<div class="price-rules"><p class="price-rules-title">' . e(__('Cheaper hours')) . '</p><ul>' . $items . '</ul></div>';
}
