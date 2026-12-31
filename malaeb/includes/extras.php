<?php
// ============================================================
//  includes/extras.php — extras with a booking: padel rackets, balls, water...
//
//  The owner says what each court offers and at what price (owner/extras.php).
//  The player picks while booking; the extras are part of the booking's price
//  (total_price), so they are paid with it: split between the players of a
//  group booking, and paid every week of a weekly booking. The court sees
//  them on its upcoming bookings, to have them ready.
//
//  In a cancellation extras always come back in full, whenever it is: nothing
//  was handed over (includes/refunds.php). Moving a booking takes them along.
//  Off until migrations/012_booking_extras.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function extras_ready(mysqli $conn): bool {
    return schema_ready($conn, '012_booking_extras.sql', ['court_extras', 'booking_extras']);
}

// What a court offers: [['extra_id','kind','price','max_qty','active'], ...].
function court_extras(mysqli $conn, int $courtId, bool $activeOnly = true): array {
    if (!extras_ready($conn)) return [];
    $s = $conn->prepare($activeOnly
        ? "SELECT extra_id, kind, price, max_qty, active FROM court_extras WHERE court_id = ? AND active = 1 ORDER BY extra_id"
        : "SELECT extra_id, kind, price, max_qty, active FROM court_extras WHERE court_id = ? ORDER BY extra_id");
    $s->bind_param("i", $courtId);
    $s->execute();
    return array_values(array_filter($s->get_result()->fetch_all(MYSQLI_ASSOC), fn($x) => isset(EXTRA_KINDS[$x['kind']])));
}

// The extras picked on the booking form (extra_<id> = how many), checked
// against what the court offers. Never more than its max, never a kind it
// does not offer.
function extras_from_post(array $offer, array $post): array {
    $out = [];
    foreach ($offer as $x) {
        $q = (int)($post['extra_' . $x['extra_id']] ?? 0);
        if ($q <= 0) continue;
        $out[] = ['extra_id' => (int)$x['extra_id'], 'kind' => $x['kind'], 'quantity' => min($q, (int)$x['max_qty']),
                  'unit_price' => (float)$x['price']];
    }
    return $out;
}

// Their price, in SAR (to add to total_price).
function extras_total(array $picked): float {
    return round(array_sum(array_map(fn($x) => $x['quantity'] * $x['unit_price'], $picked)), 2);
}

function extras_save(mysqli $conn, int $bookingId, array $picked): void {
    if (!$picked) return;
    $s = $conn->prepare("INSERT INTO booking_extras (booking_id, extra_id, kind, quantity, unit_price) VALUES (?, ?, ?, ?, ?)");
    foreach ($picked as $x) {
        $s->bind_param("iisid", $bookingId, $x['extra_id'], $x['kind'], $x['quantity'], $x['unit_price']);
        $s->execute();
    }
}

// What a booking came with.
function booking_extras(mysqli $conn, int $bookingId): array {
    if (!extras_ready($conn)) return [];
    $s = $conn->prepare("SELECT extra_id, kind, quantity, unit_price FROM booking_extras WHERE booking_id = ? ORDER BY extra_id");
    $s->bind_param("i", $bookingId);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Their part of the booking's price, in halalas.
function booking_extras_halalas(mysqli $conn, int $bookingId): int {
    return payment_amount_halalas(extras_total(array_map(fn($x) => ['quantity' => (int)$x['quantity'], 'unit_price' => (float)$x['unit_price']],
                                                         booking_extras($conn, $bookingId))));
}

// "2 × Padel racket · 1 × Water", in the page's language.
function extras_label(array $picked): string {
    return implode(' · ', array_map(fn($x) => (int)$x['quantity'] . ' × ' . __(EXTRA_KINDS[$x['kind']] ?? $x['kind']), $picked));
}

// The fields on the booking form: one number box per extra the court offers.
function extras_field_html(array $offer, array $post = []): string {
    if (!$offer) return '';
    $rows = '';
    foreach ($offer as $x) {
        $id = (int)$x['extra_id'];
        $rows .= view('partials/extra_row.html', [
            'id'    => $id,
            'name'  => __(EXTRA_KINDS[$x['kind']]),
            'price' => number_format((float)$x['price'], 2),
            'raw'   => (float)$x['price'],
            'max'   => (int)$x['max_qty'],
            'value' => max(0, min((int)$x['max_qty'], (int)($post['extra_' . $id] ?? 0))),
        ])->html;
    }
    return view('partials/extras_field.html', ['rows' => raw($rows)])->html;
}
