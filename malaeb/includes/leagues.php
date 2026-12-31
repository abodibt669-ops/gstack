<?php
// ============================================================
//  includes/leagues.php — monthly district tournaments, and results that
//  count only when both sides give the same one.
//
//  Monthly district tournament: an owner opens it on their court
//  (owner/tournaments.php): a month, the match nights (week days and a time
//  window), how long a match is, how many teams, the entry fee, and when
//  registration closes. The court is held for every match night. A captain
//  registers one of their Wagti teams (includes/teams.php) of that sport and
//  that district, and pays the fee as for any tournament. When registration
//  closes the schedule is made automatically: every team plays every other
//  team once (a round each match night), and nights not needed are freed.
//  Fewer than two teams: it is cancelled and every fee refunded in full.
//
//  Results (monthly tournament matches and team challenges): after the match
//  each captain gives the score. It counts only when both give the same
//  score. If they differ nothing counts and both see that; either can change
//  theirs. Not agreed within RESULT_AGREE_DAYS of the match: no result, it
//  counts for no one. Agreed results make the tournament table, the champion,
//  the district team ranking and the champion title on player cards.
//
//  Off until migrations/018_monthly_tournaments_titles_results.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function leagues_ready(mysqli $conn): bool {
    return tournaments_ready($conn) && social_ready($conn)
        && schema_ready($conn, '018_monthly_tournaments_titles_results.sql',
                        ['tournament_nights', 'tournament_matches', 'match_no_shows', 'tournaments.kind', 'tournament_teams.squad_id', 'team_challenges.home_score']);
}

// ---- pure ------------------------------------------------------------------

// What the two captains' scores add up to. Each side gives [home, away] or null.
// -> ['state' => 'pending'|'disputed'|'agreed', 'home' => ?int, 'away' => ?int, 'result' => ?string]
function score_state(?array $homeSays, ?array $awaySays): array {
    if ($homeSays === null || $awaySays === null) return ['state' => 'pending', 'home' => null, 'away' => null, 'result' => null];
    if ($homeSays !== $awaySays) return ['state' => 'disputed', 'home' => null, 'away' => null, 'result' => null];
    [$h, $a] = $homeSays;
    return ['state' => 'agreed', 'home' => $h, 'away' => $a, 'result' => $h > $a ? 'home' : ($h < $a ? 'away' : 'draw')];
}

function valid_score($v): ?int {
    return is_string($v) && ctype_digit($v) && (int)$v <= SCORE_MAX ? (int)$v : null;
}

// Every team plays every other once: the circle method. With an odd number,
// one team rests each round. -> [[ [home, away], ... ], ...] one list per round.
function round_robin(array $ids): array {
    $ids = array_values($ids);
    if (count($ids) < 2) return [];
    if (count($ids) % 2) $ids[] = null;
    $n = count($ids);
    $rounds = [];
    for ($r = 0; $r < $n - 1; $r++) {
        $pairs = [];
        for ($i = 0; $i < $n / 2; $i++) {
            $a = $ids[$i]; $b = $ids[$n - 1 - $i];
            if ($a === null || $b === null) continue;
            $pairs[] = ($r + $i) % 2 ? [$b, $a] : [$a, $b];     // share home and away
        }
        $rounds[] = $pairs;
        $ids = array_merge([$ids[0], $ids[$n - 1]], array_slice($ids, 1, $n - 2));   // keep the first, turn the rest
    }
    return $rounds;
}

// [rounds, matches per round] for a number of teams.
function league_capacity(int $teams): array {
    return [$teams % 2 ? $teams : $teams - 1, intdiv($teams, 2)];
}

// The match nights: dates of $month ('YYYY-MM') on the chosen week days
// (0 = Sunday ... 6 = Saturday), starting after $after.
function month_nights(string $month, array $weekdays, DateTimeImmutable $after, string $start): array {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) return [];
    $d = new DateTimeImmutable($month . '-01');
    $out = [];
    for (; $d->format('Y-m') === $month; $d = $d->modify('+1 day')) {
        if (in_array((int)$d->format('w'), $weekdays, true) && new DateTimeImmutable($d->format('Y-m-d') . ' ' . $start) > $after) $out[] = $d->format('Y-m-d');
    }
    return $out;
}

// The match slots in one night's window. A night may run past midnight: its
// end (and the late matches' times) are then past 24:00 (includes/slots.php).
function night_slots(string $start, string $end, int $minutes): array {
    $s = slot_minutes($start);
    $e = slot_minutes(slot_end($start, $end));
    $out = [];
    while ($minutes > 0 && $s + $minutes <= $e) {
        $out[] = [slot_time($s), slot_time($s + $minutes)];
        $s += $minutes;
    }
    return $out;
}

// The schedule: round r on night r, its matches one after another. Null if it
// does not fit (too few nights or slots).
function league_plan(array $entryIds, array $nights, string $start, string $end, int $minutes): ?array {
    $rounds = round_robin($entryIds);
    $slots = night_slots($start, $end, $minutes);
    if (count($rounds) > count($nights)) return null;
    $out = [];
    foreach ($rounds as $r => $pairs) {
        if (count($pairs) > count($slots)) return null;
        foreach ($pairs as $i => [$h, $a]) {
            $out[] = ['round' => $r + 1, 'home' => $h, 'away' => $a, 'date' => $nights[$r], 'start' => $slots[$i][0], 'end' => $slots[$i][1]];
        }
    }
    return $out;
}

// The table: $entries [id => name], $matches with agreed results only
// (home, away, home_score, away_score, result). Points, then goal (or point,
// or set) difference, then scored, then name. Same points, difference and
// scored share a place.
function league_standings(array $entries, array $matches): array {
    $t = [];
    foreach ($entries as $id => $name) $t[$id] = ['id' => $id, 'name' => $name, 'played' => 0, 'w' => 0, 'd' => 0, 'l' => 0, 'for' => 0, 'against' => 0, 'points' => 0];
    foreach ($matches as $m) {
        if ($m['result'] === null || !isset($t[$m['home']], $t[$m['away']])) continue;
        foreach ([['home', 'away', 'home_score', 'away_score'], ['away', 'home', 'away_score', 'home_score']] as [$me, $them, $mine, $theirs]) {
            $r = &$t[$m[$me]];
            $r['played']++; $r['for'] += $m[$mine]; $r['against'] += $m[$theirs];
            $won = $m['result'] === $me; $draw = $m['result'] === 'draw';
            $r[$won ? 'w' : ($draw ? 'd' : 'l')]++;
            $r['points'] += TEAM_POINTS[$won ? 'win' : ($draw ? 'draw' : 'loss')];
            unset($r);
        }
    }
    $rows = array_values($t);
    usort($rows, fn($a, $b) => [$b['points'], $b['for'] - $b['against'], $b['for'], $a['name']] <=> [$a['points'], $a['for'] - $a['against'], $a['for'], $b['name']]);
    $place = 0; $prev = null;
    foreach ($rows as $i => &$r) {
        $key = $r['points'] . '/' . ($r['for'] - $r['against']) . '/' . $r['for'];
        if ($key !== $prev) $place = $i + 1;
        $r['place'] = $place; $prev = $key;
    }
    return $rows;
}

// 'YYYY-MM' -> "January 2027" in the page language.
function month_label(string $ym): string {
    $names = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    return preg_match('/^(\d{4})-(\d{2})$/', $ym, $m) ? __($names[(int)$m[2] - 1]) . ' ' . $m[1] : $ym;
}

// weekday_names() is in includes/slots.php.

// ---- opening a monthly tournament --------------------------------------------

// $f: name, month, days (int list), start, end, minutes, teams, size, fee, reg_date, reg_time.
// Returns [tournament_id, error].
function league_create(mysqli $conn, array $court, int $owner, array $f): array {
    $district = district_of((string)$court['location']);
    if ($f['name'] === '' || mb_strlen($f['name']) > 100) return [0, __('Give the tournament a name (up to 100 characters).')];
    if (!$district) return [0, __('This court\'s address does not start with a district Wagti knows, so it cannot hold a district tournament.')];
    if (!$f['days']) return [0, __('Pick at least one match night.')];
    if (!valid_time($f['start']) || !valid_time($f['end'])) return [0, __('Please choose a valid start and end time.')];
    $start = normalize_time($f['start']); $end = slot_end($start, $f['end']);
    if (slot_hours($start, $end) > MAX_BOOKING_HOURS) return [0, __('A match night can be at most :hours hours.', ['hours' => MAX_BOOKING_HOURS])];
    if (!in_array((int)$f['minutes'], LEAGUE_MATCH_MINUTES, true)) return [0, __('Choose how long a match is.')];
    $slots = night_slots($start, $end, (int)$f['minutes']);
    if (!$slots) return [0, __('The match night is shorter than one match.')];
    $teams = ctype_digit((string)$f['teams']) ? (int)$f['teams'] : 0;
    if ($teams < 2 || $teams > LEAGUE_MAX_TEAMS) return [0, __('Teams must be between 2 and :max.', ['max' => LEAGUE_MAX_TEAMS])];
    $size = ctype_digit((string)$f['size']) ? (int)$f['size'] : 0;
    if ($size < 1 || $size > 15) return [0, __('Players per team must be between 1 and 15.')];
    if (!is_numeric($f['fee']) || (float)$f['fee'] < 1 || (float)$f['fee'] > 100000) return [0, __('The entry fee per team must be at least 1 SAR.')];
    $regBy = valid_date($f['reg_date']) && valid_time($f['reg_time']) ? new DateTimeImmutable($f['reg_date'] . ' ' . $f['reg_time']) : null;
    if (!$regBy || $regBy <= new DateTimeImmutable()) return [0, __('Registration must close in the future, and no later than the start.')];
    $nights = month_nights($f['month'], $f['days'], $regBy, $start);
    if (!$nights) return [0, __('No match nights left in that month after registration closes.')];
    $last = (new DateTimeImmutable('today'))->modify('+' . MAX_BOOKING_DAYS_AHEAD . ' days')->format('Y-m-d');
    if (end($nights) > $last) return [0, __('Courts can be booked up to :days days ahead: choose an earlier month.', ['days' => MAX_BOOKING_DAYS_AHEAD])];
    [$rounds, $perRound] = league_capacity($teams);
    if ($rounds > count($nights) || $perRound > count($slots)) {
        return [0, __(':teams teams need :rounds match nights of :per matches each. You have :nights nights of :slots. Add nights, make the nights longer, or take fewer teams.',
                      ['teams' => $teams, 'rounds' => $rounds, 'per' => $perRound, 'nights' => count($nights), 'slots' => count($slots)])];
    }
    $conn->begin_transaction();
    try {
        foreach ($nights as $d) {
            $clash = slot_clash($conn, (int)$court['court_id'], $d, $start, $end, ['lock' => true]);
            if ($clash !== '') {
                $conn->rollback();
                return [0, match ($clash) {
                    'closed' => __('The court is closed on :date at that time. Choose other nights or another time.', ['date' => $d]),
                    'hours'  => __('That time is outside the court\'s opening hours on :date.', ['date' => $d]) . ' ' . hours_message(court_week($conn, (int)$court['court_id']), $d),
                    default  => __('The court is already booked on :date at that time. Choose other nights or another time.', ['date' => $d]),
                }];
            }
        }
        $b = $conn->prepare("INSERT INTO bookings (user_id, court_id, booking_date, start_time, end_time, total_price, status, payment_id) VALUES (?, ?, ?, ?, ?, 0, 'confirmed', 'tournament')");
        $bids = [];
        foreach ($nights as $d) {
            $b->bind_param("iisss", $owner, $court['court_id'], $d, $start, $end);
            $b->execute();
            $bids[$d] = (int)$conn->insert_id;
        }
        $fee = payment_amount_halalas($f['fee']); $reg = $regBy->format('Y-m-d H:i:s'); $mins = (int)$f['minutes'];
        $t = $conn->prepare("INSERT INTO tournaments (court_id, owner_id, booking_id, name, kind, district, league_month, play_date, start_time, end_time, match_minutes, team_size, max_teams, fee_halalas, register_by)
                             VALUES (?, ?, ?, ?, 'monthly', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $t->bind_param("iiissssssiiiis", $court['court_id'], $owner, $bids[$nights[0]], $f['name'], $district, $f['month'], $nights[0], $start, $end, $mins, $size, $teams, $fee, $reg);
        $t->execute();
        $tid = (int)$conn->insert_id;
        $n = $conn->prepare("INSERT INTO tournament_nights (tournament_id, play_date, booking_id) VALUES (?, ?, ?)");
        foreach ($bids as $d => $bid) { $n->bind_param("isi", $tid, $d, $bid); $n->execute(); }
        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        throw $e;
    }
    audit('tournament.monthly_opened', ['tournament' => $tid, 'court' => (int)$court['court_id'], 'nights' => count($nights), 'teams' => $teams]);
    return [$tid, ''];
}

// ---- entries ---------------------------------------------------------------------

// The player's teams that may enter: they captain it, same sport and district,
// enough players, not already in.
function league_eligible_squads(mysqli $conn, array $t, int $me): array {
    $out = [];
    foreach (my_teams($conn, $me) as $sq) {
        if ((int)$sq['captain_id'] !== $me || $sq['sport'] !== $t['sport_type'] || $sq['district'] !== $t['district']) continue;
        if (count(team_member_ids($conn, (int)$sq['team_id'])) < TEAM_MIN_MEMBERS) continue;
        $in = $conn->prepare("SELECT COUNT(*) AS n FROM tournament_teams WHERE tournament_id = ? AND squad_id = ? AND (status = 'paid' OR (status = 'pending' AND created_at > NOW() - INTERVAL " . PENDING_HOLD_MINUTES . " MINUTE))");
        $in->bind_param("ii", $t['tournament_id'], $sq['team_id']);
        $in->execute();
        if ((int)$in->get_result()->fetch_assoc()['n'] === 0) $out[] = $sq;
    }
    return $out;
}

// ---- the schedule, made when registration closes ------------------------------------

// Every monthly tournament whose registration has closed and has no schedule
// yet. Runs on the tournament pages and from tools/run_jobs.php. Returns how many.
function league_schedule_due(mysqli $conn): int {
    if (!leagues_ready($conn)) return 0;
    $due = $conn->query("SELECT tournament_id FROM tournaments WHERE kind = 'monthly' AND status = 'open' AND scheduled_at IS NULL AND register_by <= NOW() LIMIT 20")->fetch_all(MYSQLI_ASSOC);
    $n = 0;
    foreach (array_column($due, 'tournament_id') as $id) {
        $t = tournament_find($conn, (int)$id);
        if ($t && league_schedule($conn, $t)) $n++;
    }
    return $n;
}

function league_nights(mysqli $conn, int $tid): array {
    $s = $conn->prepare("SELECT play_date, booking_id FROM tournament_nights WHERE tournament_id = ? ORDER BY play_date");
    $s->bind_param("i", $tid);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

function league_schedule(mysqli $conn, array $t): bool {
    $claim = $conn->prepare("UPDATE tournaments SET scheduled_at = NOW() WHERE tournament_id = ? AND scheduled_at IS NULL AND status = 'open'");
    $claim->bind_param("i", $t['tournament_id']);
    $claim->execute();
    if (!$claim->affected_rows) return false;                   // another request made it
    $entries = tournament_teams($conn, (int)$t['tournament_id']);
    if (count($entries) < 2) {
        tournament_cancel($conn, $t, 'few');
        return true;
    }
    $nights = league_nights($conn, (int)$t['tournament_id']);
    $plan = league_plan(array_map('intval', array_column($entries, 'team_id')), array_column($nights, 'play_date'), $t['start_time'], $t['end_time'], (int)$t['match_minutes']);
    if ($plan === null) {                                         // cannot happen: checked when opened
        tournament_cancel($conn, $t, 'few');
        return true;
    }
    $ins = $conn->prepare("INSERT INTO tournament_matches (tournament_id, round, home_entry, away_entry, play_date, start_time, end_time) VALUES (?, ?, ?, ?, ?, ?, ?)");
    foreach ($plan as $m) {
        $ins->bind_param("iiiisss", $t['tournament_id'], $m['round'], $m['home'], $m['away'], $m['date'], $m['start'], $m['end']);
        $ins->execute();
    }
    // Nights with no match: the court is free again.
    $used = array_unique(array_column($plan, 'date'));
    foreach ($nights as $nt) {
        if (in_array($nt['play_date'], $used, true)) continue;
        $c = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE booking_id = ?");
        $c->bind_param("i", $nt['booking_id']);
        $c->execute();
        $d = $conn->prepare("DELETE FROM tournament_nights WHERE tournament_id = ? AND play_date = ?");
        $d->bind_param("is", $t['tournament_id'], $nt['play_date']);
        $d->execute();
        if (function_exists('waitlist_sweep') && groups_ready($conn)) waitlist_sweep($conn, (int)$t['court_id'], $nt['play_date']);
    }
    // Every captain gets their first match by text.
    $first = [];
    foreach ($plan as $m) foreach (['home', 'away'] as $side) $first[$m[$side]] ??= $m;
    $p = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
    foreach ($entries as $e) {
        $m = $first[(int)$e['team_id']] ?? null;
        if (!$m) continue;
        $p->bind_param("i", $e['captain_id']);
        $p->execute();
        $vars = ['name' => $t['name'], 'when' => $m['date'] . ' ' . substr($m['start'], 0, 5)];
        sms_notify((string)($p->get_result()->fetch_assoc()['phone'] ?? ''), in_both_langs(fn() => __('Wagti: the schedule of :name is ready. Your first match is :when. See all your matches in Wagti.', $vars)));
    }
    audit('tournament.scheduled', ['tournament' => (int)$t['tournament_id'], 'teams' => count($entries), 'matches' => count($plan)]);
    return true;
}

// ---- matches and results ----------------------------------------------------------

function league_matches(mysqli $conn, int $tid): array {
    $s = $conn->prepare("SELECT m.*, h.team_name AS home_name, h.captain_id AS home_captain, h.squad_id AS home_squad,
                                a.team_name AS away_name, a.captain_id AS away_captain, a.squad_id AS away_squad
                         FROM tournament_matches m JOIN tournament_teams h ON h.team_id = m.home_entry JOIN tournament_teams a ON a.team_id = m.away_entry
                         WHERE m.tournament_id = ? ORDER BY m.play_date, m.start_time, m.match_id");
    $s->bind_param("i", $tid);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

function league_match_find(mysqli $conn, int $matchId): ?array {
    $s = $conn->prepare("SELECT tournament_id FROM tournament_matches WHERE match_id = ?");
    $s->bind_param("i", $matchId);
    $s->execute();
    $tid = $s->get_result()->fetch_assoc()['tournament_id'] ?? null;
    if (!$tid) return null;
    foreach (league_matches($conn, (int)$tid) as $m) if ((int)$m['match_id'] === $matchId) return $m;
    return null;
}

function match_over(array $m): bool {
    return slot_at($m['play_date'], $m['end_time']) <= new DateTimeImmutable();
}

// The shared step: a captain ($side 'home' or 'away') gives a score on a row
// of $table (tournament_matches or team_challenges). Returns the new state.
function result_give(mysqli $conn, string $table, int $id, string $side, int $h, int $a): array {
    $sql = [
        'tournament_matches:home' => "UPDATE tournament_matches SET home_said_home = ?, home_said_away = ? WHERE match_id = ? AND status = 'scheduled'",
        'tournament_matches:away' => "UPDATE tournament_matches SET away_said_home = ?, away_said_away = ? WHERE match_id = ? AND status = 'scheduled'",
        'team_challenges:home'    => "UPDATE team_challenges SET home_said_home = ?, home_said_away = ? WHERE challenge_id = ? AND status = 'accepted'",
        'team_challenges:away'    => "UPDATE team_challenges SET away_said_home = ?, away_said_away = ? WHERE challenge_id = ? AND status = 'accepted'",
    ][$table . ':' . $side];
    $u = $conn->prepare($sql);
    $u->bind_param("iii", $h, $a, $id);
    $u->execute();
    $read = $conn->prepare($table === 'tournament_matches'
        ? "SELECT home_said_home, home_said_away, away_said_home, away_said_away FROM tournament_matches WHERE match_id = ?"
        : "SELECT home_said_home, home_said_away, away_said_home, away_said_away FROM team_challenges WHERE challenge_id = ?");
    $read->bind_param("i", $id);
    $read->execute();
    $r = $read->get_result()->fetch_assoc();
    $st = score_state($r['home_said_home'] === null ? null : [(int)$r['home_said_home'], (int)$r['home_said_away']],
                      $r['away_said_home'] === null ? null : [(int)$r['away_said_home'], (int)$r['away_said_away']]);
    $f = $conn->prepare($table === 'tournament_matches'
        ? "UPDATE tournament_matches SET home_score = ?, away_score = ?, result = ?, status = IF(? IS NULL, status, 'played') WHERE match_id = ?"
        : "UPDATE team_challenges SET home_score = ?, away_score = ?, result = ?, status = IF(? IS NULL, status, 'played') WHERE challenge_id = ?");
    $f->bind_param("iissi", $st['home'], $st['away'], $st['result'], $st['result'], $id);
    $f->execute();
    return $st;
}

// A captain gives the score of a tournament match. Returns '' or why not.
function league_report(mysqli $conn, array $m, int $me, ?int $h, ?int $a): string {
    if ($h === null || $a === null) return __('Give both scores, as whole numbers.');
    if ($m['status'] !== 'scheduled') return __('This result is already settled.');
    if (!match_over($m)) return __('The result can be given once the game has been played.');
    $side = (int)$m['home_captain'] === $me ? 'home' : ((int)$m['away_captain'] === $me ? 'away' : null);
    if ($side === null) return __('Only the two captains can give the result.');
    $st = result_give($conn, 'tournament_matches', (int)$m['match_id'], $side, $h, $a);
    audit('tournament.result', ['match' => (int)$m['match_id'], 'by' => $side, 'state' => $st['state']]);
    return '';
}

// Unagreed results whose time is up: no result.
function results_expire(mysqli $conn): int {
    if (!leagues_ready($conn)) return 0;
    $days = RESULT_AGREE_DAYS;
    $a = $conn->prepare("UPDATE tournament_matches SET status = 'no_result' WHERE status = 'scheduled' AND TIMESTAMP(play_date, end_time) < NOW() - INTERVAL ? DAY");
    $a->bind_param("i", $days);
    $a->execute();
    $b = $conn->prepare("UPDATE team_challenges SET status = 'no_result' WHERE status = 'accepted' AND booking_id IS NOT NULL AND TIMESTAMP(play_date, end_time) < NOW() - INTERVAL ? DAY");
    $b->bind_param("i", $days);
    $b->execute();
    return $a->affected_rows + $b->affected_rows;
}

// One line for a match or challenge row: what the result is, or why there is none yet.
function result_line(array $m, bool $over): string {
    if ($m['status'] === 'played') return __('Final score: :home – :away', ['home' => $m['home_score'], 'away' => $m['away_score']]);
    if ($m['status'] === 'no_result') return __('No result: the captains did not give the same score within :days days, so it counts for no one.', ['days' => RESULT_AGREE_DAYS]);
    if (!$over) return '';
    $st = score_state($m['home_said_home'] === null ? null : [(int)$m['home_said_home'], (int)$m['home_said_away']],
                      $m['away_said_home'] === null ? null : [(int)$m['away_said_home'], (int)$m['away_said_away']]);
    return $st['state'] === 'disputed'
        ? __('The captains gave different scores, so it does not count. It counts once both give the same score, within :days days of the match.', ['days' => RESULT_AGREE_DAYS])
        : __('Waiting for both captains to give the score.');
}

// The score form for a captain (or '' when there is nothing to give).
function score_form(string $action, array $hidden, array $m, string $side, string $homeName, string $awayName): string {
    $h = $m[$side . '_said_home'] ?? ''; $a = $m[$side . '_said_away'] ?? '';
    $fields = '';
    foreach ($hidden as $k => $v) $fields .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return view('partials/score_form.html', ['action' => $action, 'csrf' => csrf_field(), 'hidden' => raw($fields),
        'home' => $homeName, 'away' => $awayName, 'h' => (string)$h, 'a' => (string)$a, 'max' => SCORE_MAX,
        'uid' => $side . (int)($m['match_id'] ?? $m['challenge_id'] ?? 0),
        'label' => $h === '' ? __('Give the score') : __('Change my score')])->html;
}

// ---- the table and the champion -------------------------------------------------------

function league_table(mysqli $conn, array $t): array {
    $entries = array_column(tournament_teams($conn, (int)$t['tournament_id']), 'team_name', 'team_id');
    $ms = array_map(fn($m) => ['home' => (int)$m['home_entry'], 'away' => (int)$m['away_entry'], 'home_score' => (int)$m['home_score'], 'away_score' => (int)$m['away_score'],
                               'result' => $m['status'] === 'played' ? $m['result'] : null], league_matches($conn, (int)$t['tournament_id']));
    return league_standings($entries, $ms);
}

// The champion entries, once every match is settled (played or no result).
// Ties at the top share it. [] while it is still going, or with no result at all.
function league_champions(mysqli $conn, array $t): array {
    $ms = league_matches($conn, (int)$t['tournament_id']);
    if (!$ms || array_filter($ms, fn($m) => $m['status'] === 'scheduled')) return [];
    if (!array_filter($ms, fn($m) => $m['status'] === 'played')) return [];
    return array_column(array_filter(league_table($conn, $t), fn($r) => $r['place'] === 1), 'id');
}
