<?php
// ============================================================
//  includes/slots.php — the one place that says whether a time on a court
//  is free, and the times themselves.
//
//  Times past midnight. A booking belongs to the date it starts on. When it
//  runs past midnight its end_time is past 24:00: 23:00 to 01:00 on 1 Jan is
//  booking_date 2027-01-01, start_time 23:00:00, end_time 25:00:00. MySQL's
//  TIME holds that, and TIMESTAMP(booking_date, end_time) is 2027-01-02 01:00,
//  so every clash test compares real moments, across the date change too.
//  People never see 25:00: forms and pages show 01:00 (clock()), and a form's
//  end that is not after its start means the next day (slot_end()).
//
//  Closed hours. An owner can close an hour that was booked by phone or at
//  the door (owner/closures.php). slot_clash() counts it like a booking, so
//  every way to book (alone, a group, weekly, a tournament night, a move,
//  a late payment, the waiting list) refuses it. An hour that is already
//  booked, or held while someone pays, can't be closed.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const SLOT_STEP_MINUTES = 30;      // bookings start and end on the hour or half hour
const NEXT_SLOT_MINUTES = 60;      // the opening's "nearest free time" is one hour
const NEXT_SLOT_LEAD_MINUTES = 10; // and starts at least this far ahead, so there is time to pay
const NEXT_SLOT_DAYS = 14;         // how far ahead it looks

// ---- the times ----

// Minutes from the start of the booking's date: "25:30:00" is 1530.
function slot_minutes(string $t): int {
    [$h, $m] = array_map('intval', array_pad(explode(':', $t), 2, '0'));
    return $h * 60 + $m;
}

// "HH:MM:00" from minutes; past 24:00 when it is the next day.
function slot_time(int $minutes): string {
    return sprintf('%02d:%02d:00', intdiv($minutes, 60), $minutes % 60);
}

// The end as stored, from a form's start and end: an end that is not after
// the start is on the next day ("23:00" to "01:00" ends at "25:00:00").
function slot_end(string $start, string $end): string {
    $s = slot_minutes($start); $e = slot_minutes($end);
    return slot_time($e > $s ? $e : $e + 1440);
}

// A time as people read it, and as a form field holds it: "25:00:00" is "01:00".
function clock(string $t): string {
    $m = slot_minutes($t) % 1440;
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

// The moment a time on a date is, past midnight included.
function slot_at(string $date, string $time): DateTimeImmutable {
    return (new DateTimeImmutable($date))->modify('+' . slot_minutes($time) . ' minutes');
}

// Does it run past midnight?
function slot_overnight(string $end): bool {
    return slot_minutes($end) > 1440;
}

// ---- is it free? ----

// SQL for "this row's time overlaps the time asked for", on bookings
// (booking_date) or court_closures (closed_date). Binds four strings, from
// slot_overlap_binds(): the dates around it (a row can only overlap from the
// day before to the day after) and the asked-for end and start as moments.
function slot_overlap_sql(string $alias = '', string $dateCol = 'booking_date'): string {
    $p = $alias === '' ? '' : $alias . '.';
    return "{$p}{$dateCol} BETWEEN ? AND ? AND TIMESTAMP({$p}{$dateCol}, {$p}start_time) < ? AND TIMESTAMP({$p}{$dateCol}, {$p}end_time) > ?";
}
function slot_overlap_binds(string $date, string $start, string $end): array {
    $d = new DateTimeImmutable($date);
    return [$d->modify('-1 day')->format('Y-m-d'), $d->modify('+1 day')->format('Y-m-d'),
            slot_at($date, $end)->format('Y-m-d H:i:s'), slot_at($date, $start)->format('Y-m-d H:i:s')];
}

// The same between two rows' columns (a waiting-list entry and a booking...).
function slot_overlap_rows(string $a, string $aDate, string $b, string $bDate): string {
    return "{$a}.{$aDate} BETWEEN {$b}.{$bDate} - INTERVAL 1 DAY AND {$b}.{$bDate} + INTERVAL 1 DAY"
         . " AND TIMESTAMP({$a}.{$aDate}, {$a}.start_time) < TIMESTAMP({$b}.{$bDate}, {$b}.end_time)"
         . " AND TIMESTAMP({$a}.{$aDate}, {$a}.end_time) > TIMESTAMP({$b}.{$bDate}, {$b}.start_time)";
}

function closures_ready(mysqli $conn): bool {
    return schema_ready($conn, '019_court_closures.sql', ['court_closures']);
}

// SQL that is true when a closed hour overlaps the bookings row $alias
// (for queries that look at many bookings at once).
function slot_closed_sql(mysqli $conn, string $alias): string {
    if (!closures_ready($conn)) return 'FALSE';
    return "EXISTS (SELECT 1 FROM court_closures cc WHERE cc.court_id = {$alias}.court_id AND "
         . slot_overlap_rows('cc', 'closed_date', $alias, 'booking_date') . ")";
}

// Is any of this time taken on this court? 'booked', 'closed' or '' (free).
//   lock          lock the rows (and the gaps) inside the caller's transaction
//   except        booking ids that don't count (the booking being moved...)
//   except_series a weekly booking whose own weeks don't count
//   busy          which bookings count; slot_busy() (confirmed, or held while
//                 someone pays) unless the caller says otherwise
//   closures      false to leave closed hours out (only for refund matching)
function slot_clash(mysqli $conn, int $courtId, string $date, string $start, string $end, array $o = []): string {
    $lock = !empty($o['lock']);
    $binds = slot_overlap_binds($date, $start, $end);
    $sql = "SELECT COUNT(*) AS n FROM bookings WHERE court_id = ? AND " . slot_overlap_sql()
         . " AND " . ($o['busy'] ?? slot_busy());
    $types = 'issss'; $args = [$courtId, ...$binds];
    foreach (array_map('intval', (array)($o['except'] ?? [])) as $id) { $sql .= " AND booking_id <> ?"; $types .= 'i'; $args[] = $id; }
    if (!empty($o['except_series'])) { $sql .= " AND (series_id IS NULL OR series_id <> ?)"; $types .= 'i'; $args[] = (int)$o['except_series']; }
    $q = $conn->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $q->bind_param($types, ...$args);
    $q->execute();
    if ((int)$q->get_result()->fetch_assoc()['n'] > 0) return 'booked';
    if (($o['closures'] ?? true) && slot_closed($conn, $courtId, $date, $start, $end, $lock)) return 'closed';
    return '';
}

function slot_closed(mysqli $conn, int $courtId, string $date, string $start, string $end, bool $forUpdate = false): bool {
    if (!closures_ready($conn)) return false;
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM court_closures WHERE court_id = ? AND " . slot_overlap_sql('', 'closed_date') . ($forUpdate ? ' FOR UPDATE' : ''));
    $binds = slot_overlap_binds($date, $start, $end);
    $q->bind_param('issss', $courtId, ...$binds);
    $q->execute();
    return (int)$q->get_result()->fetch_assoc()['n'] > 0;
}

// The message for a clash, the same everywhere.
function slot_clash_message(string $clash): string {
    return $clash === 'closed'
        ? __('The court is closed at this time. Please choose another time.')
        : __('This time slot is already booked. Please choose another time.');
}

// ---- closing an hour (the owner) ----

// Close a time on a court. 'closed', or why not: 'booked' (someone booked or
// is paying for some of it), 'closed' (already closed), or the form's problem.
function closure_add(mysqli $conn, int $courtId, int $byUser, string $date, string $start, string $end, string $note): string {
    $why = validate_closure($date, $start, $end);
    if ($why !== '') return $why;
    $start = normalize_time($start); $end = slot_end($start, $end);
    $note = mb_substr(trim($note), 0, 80);
    $conn->begin_transaction();
    try {
        // Lock as a booking does, so a booking being made at this moment and
        // this closing can't both win.
        $clash = slot_clash($conn, $courtId, $date, $start, $end, ['lock' => true]);
        if ($clash !== '') { $conn->rollback(); return $clash; }
        $ins = $conn->prepare("INSERT INTO court_closures (court_id, closed_date, start_time, end_time, note, created_by) VALUES (?, ?, ?, ?, ?, ?)");
        $ins->bind_param("issssi", $courtId, $date, $start, $end, $note, $byUser);
        $ins->execute();
        $id = (int)$conn->insert_id;
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    audit('owner.hours_closed', ['court' => $courtId, 'closure' => $id, 'date' => $date, 'from' => $start, 'to' => $end]);
    // Someone waiting for this time will not get it now; nothing to tell them.
    return 'closed_ok';
}

// The form's rules: as a booking's, but a closing may be up to a whole day.
function validate_closure(string $date, string $start, string $end): string {
    if (!valid_date($date)) return __('Please choose a valid date.');
    if (!valid_time($start) || !valid_time($end)) return __('Please choose a valid start and end time.');
    if (!on_half_hour($start) || !on_half_hour($end)) return __('Times must be on the hour or half hour.');
    $s = normalize_time($start); $e = slot_end($s, $end);
    if (slot_at($date, $e) <= new DateTimeImmutable()) return __('This time has already passed.');
    if (slot_minutes($e) > 32 * 60) return __('A closed time can run past midnight until 08:00 at most. Close the next day on its own.');
    $today = new DateTimeImmutable('today');
    if (new DateTimeImmutable($date) > $today->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')) {
        return __('You can only close up to :days days ahead.', ['days' => MAX_BOOKING_DAYS_AHEAD]);
    }
    return '';
}

// Open a closed time again. False if it is not this court's.
function closure_remove(mysqli $conn, int $courtId, int $closureId): bool {
    $d = $conn->prepare("DELETE FROM court_closures WHERE closure_id = ? AND court_id = ?");
    $d->bind_param("ii", $closureId, $courtId);
    $d->execute();
    if ($d->affected_rows < 1) return false;
    audit('owner.hours_opened', ['court' => $courtId, 'closure' => $closureId]);
    // Someone waiting for this time can have it now.
    if (groups_ready($conn)) waitlist_sweep($conn);
    return true;
}

// A court's closed times that have not ended yet, soonest first.
function court_closures(mysqli $conn, int $courtId): array {
    if (!closures_ready($conn)) return [];
    $q = $conn->prepare("SELECT closure_id, closed_date, start_time, end_time, note FROM court_closures
                         WHERE court_id = ? AND TIMESTAMP(closed_date, end_time) > NOW()
                         ORDER BY closed_date, start_time");
    $q->bind_param("i", $courtId);
    $q->execute();
    return $q->get_result()->fetch_all(MYSQLI_ASSOC);
}

// ---- the nearest free time (the opening's bar) ----

// Pure: the first start on a SLOT_STEP_MINUTES step at or after $from where
// $minutes are free of every [from, to) in $taken (moments as Unix seconds).
// Null when there is none before $until.
function first_free_start(int $from, int $until, int $minutes, array $taken): ?int {
    $step = SLOT_STEP_MINUTES * 60;
    $t = (int)(ceil($from / $step) * $step);
    usort($taken, fn($a, $b) => $a[0] <=> $b[0]);
    while ($t + $minutes * 60 <= $until) {
        $end = $t + $minutes * 60; $moved = false;
        foreach ($taken as [$a, $b]) {
            if ($a < $end && $b > $t) { $t = (int)(ceil($b / $step) * $step); $moved = true; break; }
        }
        if (!$moved) return $t;
    }
    return null;
}

// What takes time on these courts from the day before $since on (a booking
// from the night before can still be running): [court_id => [[from, to], ...]]
// in Unix seconds. Bookings that hold their time (slot_busy()) and closed hours.
function courts_taken(mysqli $conn, array $courtIds, DateTimeImmutable $since): array {
    $taken = [];
    $ids = array_values(array_unique(array_map('intval', $courtIds)));
    if (!$ids) return $taken;
    $in = implode(',', $ids);                      // integers only
    $day = $since->modify('-1 day')->format('Y-m-d');
    // The times are read as the site's local time (Riyadh) here in PHP, not
    // by the database, whose own clock may be set to another zone.
    $moment = fn(string $date, string $time): int => slot_at($date, $time)->getTimestamp();
    $b = $conn->prepare("SELECT court_id, booking_date AS d, start_time AS a, end_time AS z
                         FROM bookings WHERE court_id IN ($in) AND booking_date >= ? AND " . slot_busy());
    $b->bind_param("s", $day);
    $b->execute();
    foreach ($b->get_result() as $r) $taken[(int)$r['court_id']][] = [$moment($r['d'], $r['a']), $moment($r['d'], $r['z'])];
    if (closures_ready($conn)) {
        $c = $conn->prepare("SELECT court_id, closed_date AS d, start_time AS a, end_time AS z
                             FROM court_closures WHERE court_id IN ($in) AND closed_date >= ?");
        $c->bind_param("s", $day);
        $c->execute();
        foreach ($c->get_result() as $r) $taken[(int)$r['court_id']][] = [$moment($r['d'], $r['a']), $moment($r['d'], $r['z'])];
    }
    return $taken;
}

// The first free time of $minutes on one court from $from (not before now),
// within NEXT_SLOT_DAYS. Null if none.
function court_next_free(mysqli $conn, int $courtId, DateTimeImmutable $from, int $minutes): ?DateTimeImmutable {
    $now = new DateTimeImmutable();
    if ($from < $now) $from = $now;
    $t = first_free_start($from->getTimestamp(), $from->modify('+' . NEXT_SLOT_DAYS . ' days')->getTimestamp(), $minutes,
                          courts_taken($conn, [$courtId], $from)[$courtId] ?? []);
    return $t === null ? null : (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(date_default_timezone_get()));
}

// The nearest free hour of each sport, by the booking page's own rules: a
// court that is listed and open (not under maintenance), not booked, not held
// while someone pays, not closed by its owner, and not started yet. Never
// cached: it is asked on every load. ['Football' => ['start' => ISO time,
// 'court' => name, 'courtEn' => name, 'url' => booking link] or null, ...].
function next_free_slots(mysqli $conn, ?DateTimeImmutable $now = null): array {
    $now ??= new DateTimeImmutable();
    $from = $now->getTimestamp() + NEXT_SLOT_LEAD_MINUTES * 60;
    $until = $now->modify('+' . NEXT_SLOT_DAYS . ' days')->getTimestamp();
    $out = array_fill_keys(SPORTS, null);
    $courts = $conn->query("SELECT court_id, name, sport_type, price_per_hour FROM courts
                            WHERE status = 'available' AND is_published = 1 ORDER BY price_per_hour, court_id")->fetch_all(MYSQLI_ASSOC);
    if (!$courts) return $out;
    $taken = courts_taken($conn, array_column($courts, 'court_id'), $now);
    $best = [];
    foreach ($courts as $court) {
        $t = first_free_start($from, $until, NEXT_SLOT_MINUTES, $taken[(int)$court['court_id']] ?? []);
        $s = $court['sport_type'];
        // the earliest; the cheaper court when two are free at the same time (they come cheapest first)
        if ($t !== null && (!isset($best[$s]) || $t < $best[$s][0])) $best[$s] = [$t, $court];
    }
    $zone = new DateTimeZone(date_default_timezone_get());
    foreach ($best as $s => [$t, $court]) {
        $at = (new DateTimeImmutable('@' . $t))->setTimezone($zone);
        $to = $at->modify('+' . NEXT_SLOT_MINUTES . ' minutes');
        $out[$s] = [
            'start'   => $at->format(DATE_ATOM),
            // Courts have one name for now, the same in both languages.
            'court'   => $court['name'],
            'courtEn' => $court['name'],
            // the booking page with this time filled in (and checked again there)
            'url'     => 'booking.php?court_id=' . (int)$court['court_id'] . '&date=' . $at->format('Y-m-d')
                       . '&start=' . $at->format('H:i') . '&end=' . $to->format('H:i'),
        ];
    }
    return $out;
}

// The bar's words for one sport's nearest free time, for the first paint of
// the home page (the script keeps them up to date after that, with the same
// rules: js/opening.js dayWord()). "Tonight" from 6 PM, and until 1 AM.
function next_slot_words(?array $s, string $sport, ?DateTimeImmutable $now = null): array {
    $now ??= new DateTimeImmutable();
    if (!$s) return ['label' => __($sport), 'time' => __('No free time soon'), 'court' => '', 'go' => __('View'),
                     'href' => '#op-courts', 'class' => ' is-empty'];
    $at = new DateTimeImmutable($s['start']);
    $at = $at->setTimezone($now->getTimezone());
    $h = (int)$at->format('G');
    $late = $h < 1;                                     // just after midnight: still tonight
    $day = (int)$at->modify($late ? '-1 day' : '+0 days')->setTime(0, 0)->diff($now->setTime(0, 0))->format('%r%a') * -1;
    $word = $day <= 0 ? __($h >= 18 || $late ? 'Tonight' : 'Today')
          : ($day === 1 ? __('Tomorrow') : __($at->modify($late ? '-1 day' : '+0 days')->format('l')));
    $time = ltr_isolate($at->format('g:i')) . ' ' . __($h < 12 ? 'AM' : 'PM');
    return ['label' => __('Next free time') . (current_lang() === 'ar' ? '، ' : ', ') . __($sport),
            'time' => $word . ' ' . $time, 'court' => $s['court'], 'go' => __('Book'),
            'href' => $s['url'], 'class' => ''];
}
