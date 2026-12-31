<?php
// index.php — HOME (logic). Builds data, fills templates/index.html, prints page.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/opening_frames.php';

reminders_send($conn);      // with no schedule, the home page sends the reminders that are due
lastminute_alerts($conn);   // and the last-minute alerts (includes/lastminute.php)

$amenCols = amenities_cols($conn);      // fixed column names
$featured = $conn->query(
    "SELECT court_id, name, sport_type, location, price_per_hour, {$amenCols}
     FROM courts WHERE status = 'available' AND is_published = 1
     ORDER BY price_per_hour ASC LIMIT 3"
);

// build the featured cards by filling the court_card.html partial once per court
$cards = '';
while ($c = $featured->fetch_assoc()) {
    // view() escapes every value on its own now, so the page cannot break (or
    // be attacked) because someone named a court with a stray < in it.
    $cards .= view('partials/court_card.html', [
        'sport'    => $c['sport_type'],
        'sport_label' => __($c['sport_type']),
        'name'     => $c['name'],
        'location' => $c['location'],
        'price'    => number_format((float)$c['price_per_hour'], 0),
        'hours'    => raw(hours_today_html(court_week($conn, (int)$c['court_id']))),
        'amenities'=> raw(amenities_badges_html($c)),
        'action'   => raw('<a class="btn btn-dark btn-sm" href="booking.php?court_id='
                          . (int)$c['court_id'] . '">' . e(__('Book')) . '</a>'),
    ])->html;
}

// hero search: same sport list courts.php validates against, so the form can
// only ever submit a value the listing accepts.
$sportOptions = '';
foreach (SPORTS as $s) {
    $sportOptions .= '<option value="' . e($s) . '">' . e(__($s)) . '</option>';
}

// Real numbers, counted from the catalogue on every load — never hard-coded.
// Sports and districts describe what a visitor can actually browse, so unlisted
// courts are left out; the starting price is a promise about what can be booked
// right now, so it counts published AND available only.
$stats = $conn->query(
    "SELECT
        (SELECT COUNT(DISTINCT sport_type) FROM courts WHERE is_published = 1)             AS sports,
        (SELECT COUNT(DISTINCT location)   FROM courts WHERE is_published = 1)             AS districts,
        (SELECT MIN(price_per_hour) FROM courts
          WHERE status = 'available' AND is_published = 1)                                 AS from_price"
)->fetch_assoc();

// The opening: every listed court (under maintenance too, shown as such),
// each card a real link to its booking page, plus the sport pickers.
$openingCards = '';
$all = $conn->query(
    "SELECT court_id, name, sport_type, location, price_per_hour, status
     FROM courts WHERE is_published = 1 ORDER BY FIELD(sport_type, 'Football', 'Padel', 'Basketball', 'Volleyball', 'Tennis'), price_per_hour"
);
while ($c = $all->fetch_assoc()) {
    $openingCards .= view($c['status'] === 'available' ? 'partials/opening_card.html' : 'partials/opening_card_closed.html', [
        'id'          => (int)$c['court_id'],
        'sport'       => $c['sport_type'],
        'sport_label' => __($c['sport_type']),
        'name'        => $c['name'],
        'location'    => $c['location'],
        'price'       => number_format((float)$c['price_per_hour'], 0),
    ])->html;
}
$sportButtons = '';
$filterButtons = '<button type="button" data-sport="" aria-pressed="true">' . e(__('All')) . '</button>';
foreach (SPORTS as $i => $s) {
    $sportButtons  .= '<button type="button" data-sport="' . e($s) . '" aria-pressed="' . ($i === 0 ? 'true' : 'false') . '"><i></i>' . e(__($s)) . '</button>';
    $filterButtons .= '<button type="button" data-sport="' . e($s) . '" aria-pressed="false">' . e(__($s)) . '</button>';
}

// The opening's still pictures for the first paint, the football court (the
// script swaps them when another sport is picked), with the files' version.
$frames = opening_frames();
$next = next_free_slots($conn);
$bar  = next_slot_words($next['Football'], 'Football');
header('Cache-Control: no-store');            // the nearest free time is worked out on every load
$pic = fn(string $f): string => 'img/opening/film/' . $f . '?v=' . ($frames['v'] ?? '');

$content = view('index.html', [
    'opening_cards'  => raw($openingCards),
    // the opening's pictures, counted and versioned (includes/opening_frames.php)
    'opening_frames' => $frames ? json_encode($frames) : '',
    'still_phone' => $pic('Football/p/000.webp'),     'still_wide' => $pic('Football/w/000.webp'),
    'front_phone' => $pic('front-Football-p.webp'),   'front_wide' => $pic('front-Football-w.webp'),
    'ball_phone'  => $pic('Football/p/052.webp'),     'ball_wide'  => $pic('Football/w/052.webp'),
    'clock_phone' => $pic('Football/c/p.webp'),       'clock_wide' => $pic('Football/c/w.webp'),
    'end_phone'   => $pic('Football/p/111.webp'),     'end_wide'   => $pic('Football/w/111.webp'),
    // the bar: the real nearest free time of each sport, worked out now (never cached)
    'next_slots' => raw(json_encode($next, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)),
    'next_zone'  => date_default_timezone_get(),
    'next_label' => $bar['label'], 'next_time' => $bar['time'], 'next_court' => $bar['court'],
    'next_go'    => $bar['go'], 'next_href' => $bar['href'], 'next_class' => $bar['class'],
    'sport_buttons'  => raw($sportButtons),
    'filter_buttons' => raw($filterButtons),
    'sport_options' => raw($sportOptions),
    'stat_sports'   => (int)$stats['sports'],
    'stat_districts'=> (int)$stats['districts'],
    'stat_price'    => number_format((float)$stats['from_price'], 0),
    'cards'         => raw($cards),
]);

render_page('Home', $content);
