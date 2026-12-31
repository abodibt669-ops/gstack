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
//
//  Opening hours. An owner sets when each court opens and closes on each day
//  of the week (owner/hours.php), a day off included, and hours that run past
//  midnight (4 PM to 3 AM: 16:00 to 27:00, the hours after midnight belong to
//  the day it opened). slot_clash() refuses a time outside them ('hours'), and
//  the nearest free time counts the closed hours as taken. A court with no
//  set hours can be booked at any time. Bookings made before the hours
//  changed stay valid: the payment callbacks don't test the hours.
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
//   hours         false to leave the opening hours out (a booking already
//                 made, finishing its payment, stays valid)
// 'hours' when the time is outside the court's opening hours.
function slot_clash(mysqli $conn, int $courtId, string $date, string $start, string $end, array $o = []): string {
    if (($o['hours'] ?? true) && !hours_allow(court_week($conn, $courtId), $date, $start, $end)) return 'hours';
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
    return match ($clash) {
        'closed' => __('The court is closed at this time. Please choose another time.'),
        'hours'  => __('This time is outside the court\'s opening hours. Please choose another time.'),
        default  => __('This time slot is already booked. Please choose another time.'),
    };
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
    // and the hours the court is not open
    foreach (courts_weeks($conn, $ids) as $id => $week) {
        foreach (hours_closed_spans($week, $since, NEXT_SLOT_DAYS + 1) as $span) $taken[$id][] = $span;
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
// court that is listed and open (not under maintenance), inside its opening
// hours, not booked, not held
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
        // A last-minute price on this hour (includes/lastminute.php) rides along with the court's name.
        $deal = function_exists('lastminute_percent') ? lastminute_percent($conn, (int)$court['court_id'], $at->format('Y-m-d'), $at->format('H:i'), $now) : 0;
        [$dealAr, $dealEn] = $deal ? explode("\n", in_both_langs(fn() => ' · ' . __(':pct% off', ['pct' => $deal]))) : ['', ''];
        $out[$s] = [
            'start'   => $at->format(DATE_ATOM),
            // Courts have one name for now, the same in both languages.
            'court'   => $court['name'] . $dealAr,
            'courtEn' => $court['name'] . $dealEn,
            'deal'    => $deal,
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
            'time' => $word . ' ' . $time, 'court' => current_lang() === 'ar' ? $s['court'] : ($s['courtEn'] ?? $s['court']), 'go' => __('Book'),
            'href' => $s['url'], 'class' => ''];
}

// ---- opening hours ----

function hours_ready(mysqli $conn): bool {
    return schema_ready($conn, '020_court_hours.sql', ['court_hours']);
}

function special_ready(mysqli $conn): bool {
    return schema_ready($conn, '022_special_hours.sql', ['court_special_hours']);
}

// Courts' weeks: [court_id => [weekday 0-6 (Sunday first) => [opens, closes]
// in minutes from that day's midnight (closes past 1440 after midnight), or
// null on a day off]]. A court with no set hours is left out: it can be
// booked at any time. Read once per request; hours_forget() after a change.
// Special hours (Ramadan, Eid: migration 022) ride along under 'special':
// [['id', 'kind', 'from' => 'Y-m-d', 'to' => 'Y-m-d', 'h' => [opens, closes]
// or null], ...], the ones not over before yesterday. A court with special
// hours but no weekly ones is open all day outside them ('weekly' => false).
function courts_weeks(mysqli $conn, array $courtIds): array {
    static $seen = [];
    if ($courtIds === [-1]) { $seen = []; return []; }
    $ids = array_values(array_unique(array_map('intval', $courtIds)));
    $need = array_values(array_diff($ids, array_keys($seen)));
    if ($need && hours_ready($conn)) {
        foreach ($need as $id) $seen[$id] = [];
        $in = implode(',', $need);                 // integers only
        $rows = $conn->query("SELECT court_id, weekday, is_closed, opens_at, closes_at FROM court_hours WHERE court_id IN ($in)");
        foreach ($rows as $r) {
            $id = (int)$r['court_id'];
            if (!$seen[$id]) $seen[$id] = array_fill(0, 7, null);
            $seen[$id][(int)$r['weekday']] = (int)$r['is_closed'] ? null : [slot_minutes($r['opens_at']), slot_minutes($r['closes_at'])];
        }
        if (special_ready($conn)) {
            $rows = $conn->query("SELECT special_id, court_id, kind, from_date, to_date, is_closed, opens_at, closes_at FROM court_special_hours
                                  WHERE court_id IN ($in) AND to_date >= CURDATE() - INTERVAL 1 DAY ORDER BY from_date");
            foreach ($rows as $r) {
                $id = (int)$r['court_id'];
                if (!$seen[$id]) $seen[$id] = array_fill(0, 7, [0, 1440]) + ['weekly' => false];
                $seen[$id]['special'][] = ['id' => (int)$r['special_id'], 'kind' => $r['kind'], 'from' => $r['from_date'], 'to' => $r['to_date'],
                                           'h' => (int)$r['is_closed'] ? null : [slot_minutes($r['opens_at']), slot_minutes($r['closes_at'])]];
            }
        }
    }
    $out = [];
    foreach ($ids as $id) if (!empty($seen[$id])) $out[$id] = $seen[$id];
    return $out;
}

function court_week(mysqli $conn, int $courtId): array {
    return courts_weeks($conn, [$courtId])[$courtId] ?? [];
}

function hours_forget(mysqli $conn): void {
    courts_weeks($conn, [-1]);
}

// Pure: [from, to) spans sorted and joined where they touch or overlap.
function spans_join(array $spans): array {
    usort($spans, fn($a, $b) => $a[0] <=> $b[0]);
    $out = [];
    foreach ($spans as [$a, $b]) {
        $n = count($out);
        if ($n && $a <= $out[$n - 1][1]) $out[$n - 1][1] = max($out[$n - 1][1], $b);
        else $out[] = [$a, $b];
    }
    return $out;
}

function weekday_of(string $date): int {
    return (int)(new DateTimeImmutable($date))->format('w');
}

// Pure: the open spans around $date in minutes from its midnight: the night
// before's hours after midnight, the day's own and the next day's, joined.
function hours_spans(array $week, string $date): array {
    $d0 = new DateTimeImmutable($date);
    $spans = [];
    foreach ([-1, 0, 1] as $k) {
        $h = hours_day($week, $d0->modify($k . ' day')->format('Y-m-d'));
        if ($h) $spans[] = [$h[0] + 1440 * $k, $h[1] + 1440 * $k];
    }
    return spans_join($spans);
}

// Pure: the special period (Ramadan, Eid) $date falls in, or null.
function hours_special_for(array $week, string $date): ?array {
    foreach ($week['special'] ?? [] as $sp) if ($sp['from'] <= $date && $date <= $sp['to']) return $sp;
    return null;
}

// Pure: $date's hours: [opens, closes], or null when closed that day. A
// special period replaces the weekly day.
function hours_day(array $week, string $date): ?array {
    $sp = hours_special_for($week, $date);
    return $sp ? $sp['h'] : ($week[weekday_of($date)] ?? null);
}

// Are weekly hours set (not only special ones)?
function hours_weekly_set(array $week): bool {
    return $week !== [] && ($week['weekly'] ?? true);
}

// Pure: is start..end on $date inside the opening hours? Always, with none set.
function hours_allow(array $week, string $date, string $start, string $end): bool {
    if (!$week) return true;
    $a = slot_minutes($start); $z = slot_minutes($end);
    if ($z <= $a) $z += 1440;
    foreach (hours_spans($week, $date) as [$s, $e]) {
        if ($a >= $s && $z <= $e) return true;
    }
    return false;
}

// Pure: the times the court is not open, as [from, to) Unix seconds, from the
// day before $since to $days days after it. None when no hours are set.
function hours_closed_spans(array $week, DateTimeImmutable $since, int $days): array {
    if (!$week) return [];
    $day0 = $since->setTime(0, 0)->modify('-1 day');
    $open = [];
    for ($i = -1; $i <= $days + 1; $i++) {
        $d = $day0->modify(($i >= 0 ? '+' : '') . $i . ' days');
        $h = hours_day($week, $d->format('Y-m-d'));
        if ($h) $open[] = [$d->modify('+' . $h[0] . ' minutes')->getTimestamp(), $d->modify('+' . $h[1] . ' minutes')->getTimestamp()];
    }
    $t = $day0->getTimestamp(); $end = $day0->modify('+' . ($days + 2) . ' days')->getTimestamp();
    $closed = [];
    foreach (spans_join($open) as [$a, $b]) {
        if ($b <= $t) continue;
        if ($a > $t) $closed[] = [$t, min($a, $end)];
        $t = max($t, $b);
        if ($t >= $end) break;
    }
    if ($t < $end) $closed[] = [$t, $end];
    return $closed;
}

function weekday_names(): array {
    return ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
}

// One day's hours as people read them: "16:00 - 03:00", "Open 24 hours" or "Closed".
function hours_words(?array $h): string {
    if (!$h) return __('Closed');
    if ($h[1] - $h[0] >= 1440) return __('Open 24 hours');
    return time_range(slot_time($h[0]), slot_time($h[1]));
}

// Why a time on $date is refused, with that day's hours.
function hours_message(array $week, string $date): string {
    $w = weekday_of($date); $h = hours_day($week, $date);
    $day = __(weekday_names()[$w]);
    if ($sp = hours_special_for($week, $date)) {
        $kind = __(SPECIAL_KINDS[$sp['kind']] ?? 'Special hours');
        return $h
            ? __('On :date (:kind) this court is open :hours. Please choose a time inside those hours.', ['date' => ltr_isolate($date), 'kind' => $kind, 'hours' => hours_words($h)])
            : __('This court is closed on :date (:kind). Please choose another day.', ['date' => ltr_isolate($date), 'kind' => $kind]);
    }
    return $h
        ? __('On :day this court is open :hours. Please choose a time inside those hours.', ['day' => $day, 'hours' => hours_words($h)])
        : __('This court is closed on :day. Please choose another day.', ['day' => $day]);
}

// Save a court's week. $days: weekday => ['closed' => bool, 'opens' => 'HH:MM',
// 'closes' => 'HH:MM']. '' or why not. Bookings already made are kept.
function hours_save(mysqli $conn, int $courtId, array $days): string {
    $rows = [];
    for ($w = 0; $w < 7; $w++) {
        $d = $days[$w] ?? null;
        if (!$d) return __('Fill in every day.');
        if (!empty($d['closed'])) { $rows[$w] = [1, '00:00:00', '24:00:00']; continue; }
        $o = (string)($d['opens'] ?? ''); $c = (string)($d['closes'] ?? '');
        $day = __(weekday_names()[$w]);
        if (!valid_time($o) || !valid_time($c)) return __('Give :day an opening and a closing time, or tick "Day off".', ['day' => $day]);
        if (slot_minutes($o) % SLOT_STEP_MINUTES || slot_minutes($c) % SLOT_STEP_MINUTES)
            return __('Use times on the hour or half hour (:day).', ['day' => $day]);
        $o = normalize_time($o);
        // a closing time that is not after the opening is after midnight; the same time is 24 hours
        $cm = slot_minutes($c) > slot_minutes($o) ? slot_minutes($c) : slot_minutes($c) + 1440;
        $rows[$w] = [0, $o, slot_time($cm)];
    }
    $conn->begin_transaction();
    try {
        $q = $conn->prepare("INSERT INTO court_hours (court_id, weekday, is_closed, opens_at, closes_at) VALUES (?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE is_closed = VALUES(is_closed), opens_at = VALUES(opens_at), closes_at = VALUES(closes_at)");
        foreach ($rows as $w => [$closed, $o, $c]) {
            $q->bind_param("iiiss", $courtId, $w, $closed, $o, $c);
            $q->execute();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    hours_forget($conn);
    audit('court.hours_set', ['court' => $courtId]);
    return '';
}

// Remove a court's hours: it can be booked at any time again.
function hours_clear(mysqli $conn, int $courtId): void {
    $q = $conn->prepare("DELETE FROM court_hours WHERE court_id = ?");
    $q->bind_param("i", $courtId);
    $q->execute();
    hours_forget($conn);
    audit('court.hours_cleared', ['court' => $courtId]);
}

// Upcoming bookings on a court (confirmed, or held while someone pays) that
// fall outside its opening hours. They stay valid; the owner is told.
function hours_outside_bookings(mysqli $conn, int $courtId): array {
    $week = court_week($conn, $courtId);
    if (!$week) return [];
    $q = $conn->prepare("SELECT b.booking_id, b.booking_date, b.start_time, b.end_time, b.status, u.full_name AS customer
                         FROM bookings b JOIN users u ON u.user_id = b.user_id
                         WHERE b.court_id = ? AND b.booking_date >= ? AND " . slot_busy('b') . "
                         ORDER BY b.booking_date, b.start_time");
    $day = (new DateTimeImmutable('yesterday'))->format('Y-m-d');
    $q->bind_param("is", $courtId, $day);
    $q->execute();
    $now = new DateTimeImmutable();
    return array_values(array_filter($q->get_result()->fetch_all(MYSQLI_ASSOC), fn($b) =>
        slot_at($b['booking_date'], $b['end_time']) > $now && !hours_allow($week, $b['booking_date'], $b['start_time'], $b['end_time'])));
}


// Today's hours in a line, for a court card: "Open today 16:00 - 03:00",
// "Closed today" or "Open 24 hours today". '' with no set hours.
function hours_today_html(array $week, ?string $date = null): string {
    if (!$week) return '';
    $date ??= date('Y-m-d');
    $sp = hours_special_for($week, $date);
    if (!$sp && !hours_weekly_set($week)) return '';
    $h = hours_day($week, $date);
    $text = !$h ? __('Closed today')
          : ($h[1] - $h[0] >= 1440 ? __('Open 24 hours today') : __('Open today :hours', ['hours' => hours_words($h)]));
    if ($sp) $text .= ' · ' . __(SPECIAL_KINDS[$sp['kind']] ?? 'Special hours');
    return '<p class="court-hours-line' . ($h ? '' : ' is-closed') . '">' . e($text) . '</p>';
}

// The week's hours for the booking page, today first in bold. '' with none.
function hours_week_html(array $week, ?string $date = null): string {
    if (!$week) return '';
    $date ??= date('Y-m-d');
    $today = weekday_of($date);
    $items = '';
    if (hours_weekly_set($week)) foreach (weekday_names() as $w => $name) {
        $items .= '<li' . ($w === $today ? ' class="is-today"' : '') . '><span>' . e(__($name)) . ($w === $today ? ' · ' . e(__('Today')) : '')
                . '</span> <span class="nw">' . e(hours_words($week[$w])) . '</span></li>';
    }
    $special = '';
    foreach ($week['special'] ?? [] as $sp) {
        if ($sp['to'] < $date) continue;
        $now = $sp['from'] <= $date;
        $special .= '<li' . ($now ? ' class="is-today"' : '') . '><span>' . e(__(SPECIAL_KINDS[$sp['kind']] ?? 'Special hours'))
                  . ' <span class="nw">' . e(date_range_words($sp['from'], $sp['to'])) . '</span></span> <span class="nw">' . e(hours_words($sp['h'])) . '</span></li>';
    }
    if ($items === '' && $special === '') return '';
    return '<div class="court-hours"><p class="court-hours-title">' . e(__('Opening hours')) . '</p>'
         . ($items !== '' ? '<ul>' . $items . '</ul>' : '<p class="court-hours-note">' . e(__('Open at any time, except:')) . '</p>')
         . ($special !== '' ? ($items !== '' ? '<p class="court-hours-title court-hours-sub">' . e(__('Special hours')) . '</p>' : '') . '<ul class="court-hours-special">' . $special . '</ul>' : '')
         . '<p class="court-hours-note">' . e(__('Times after midnight belong to the evening before.')) . '</p></div>';
}

// The week for the booking form's script: 7 entries of [opens, closes] in
// minutes, or null on a day off; [] when no hours are set.
// {"days": [...], "special": [{"from", "to", "h"}]}; days is [] with none set.
function hours_json(array $week): string {
    if (!$week) return json_encode(['days' => [], 'special' => []]);
    $days = [];
    for ($w = 0; $w < 7; $w++) $days[] = $week[$w] ?? null;
    return json_encode(['days' => $days, 'special' => array_map(fn($sp) => ['from' => $sp['from'], 'to' => $sp['to'], 'h' => $sp['h']], $week['special'] ?? [])]);
}

// "1 Mar - 29 Mar 2027" style, in the page's language ("1 Mar 2027" for one day).
function date_range_words(string $from, string $to): string {
    $f = new DateTimeImmutable($from); $t = new DateTimeImmutable($to);
    $one = fn(DateTimeImmutable $d, bool $year) => $d->format('j') . ' ' . __($d->format('M')) . ($year ? ' ' . $d->format('Y') : '');
    return $from === $to ? $one($f, true) : $one($f, $f->format('Y') !== $t->format('Y')) . ' - ' . $one($t, true);
}

// ---- special hours (Ramadan, Eid) ----

// Add a period. $f: kind, from, to, closed, opens, closes. '' or why not.
function special_add(mysqli $conn, int $courtId, array $f): string {
    $kind = (string)($f['kind'] ?? '');
    if (!isset(SPECIAL_KINDS[$kind])) return __('Please choose what the special hours are for.');
    $from = (string)($f['from'] ?? ''); $to = (string)($f['to'] ?? '');
    if (!valid_date($from) || !valid_date($to)) return __('Please choose the first and last day.');
    if ($to < $from) return __('The last day can\'t be before the first day.');
    if ($to < date('Y-m-d')) return __('Those days are over already.');
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1 > SPECIAL_HOURS_MAX_DAYS)
        return __('Special hours can cover at most :days days at a time.', ['days' => SPECIAL_HOURS_MAX_DAYS]);
    $closed = !empty($f['closed']) ? 1 : 0;
    $o = '00:00:00'; $c = '24:00:00';
    if (!$closed) {
        $o = (string)($f['opens'] ?? ''); $c = (string)($f['closes'] ?? '');
        if (!valid_time($o) || !valid_time($c)) return __('Give an opening and a closing time, or tick "Closed".');
        if (slot_minutes($o) % SLOT_STEP_MINUTES || slot_minutes($c) % SLOT_STEP_MINUTES) return __('Use times on the hour or half hour.');
        $o = normalize_time($o);
        $cm = slot_minutes($c) > slot_minutes($o) ? slot_minutes($c) : slot_minutes($c) + 1440;
        $c = slot_time($cm);
    }
    $q = $conn->prepare("SELECT COUNT(*) AS n FROM court_special_hours WHERE court_id = ? AND from_date <= ? AND to_date >= ?");
    $q->bind_param("iss", $courtId, $to, $from);
    $q->execute();
    if ((int)$q->get_result()->fetch_assoc()['n']) return __('These days overlap special hours you have already set. Remove those first.');
    $i = $conn->prepare("INSERT INTO court_special_hours (court_id, kind, from_date, to_date, is_closed, opens_at, closes_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $i->bind_param("isssiss", $courtId, $kind, $from, $to, $closed, $o, $c);
    $i->execute();
    hours_forget($conn);
    audit('court.special_hours_set', ['court' => $courtId, 'kind' => $kind, 'from' => $from, 'to' => $to]);
    return '';
}

function special_remove(mysqli $conn, int $courtId, int $specialId): bool {
    $d = $conn->prepare("DELETE FROM court_special_hours WHERE special_id = ? AND court_id = ?");
    $d->bind_param("ii", $specialId, $courtId);
    $d->execute();
    hours_forget($conn);
    if ($d->affected_rows) audit('court.special_hours_removed', ['court' => $courtId, 'special' => $specialId]);
    return $d->affected_rows > 0;
}
