<?php
// ============================================================
//  includes/teams.php — teams, team challenges, and the team ranking.
//
//  A team: one sport, one district, a captain who invites friends; a friend
//  joins by saying yes. Its level is the average level of its members
//  (player_level: the overall from ratings, or the card's level for a new
//  player).
//  A challenge: a captain challenges a team of the same sport whose level is
//  within OPEN_MATCH_BAND, proposing a court and time. When the other captain
//  accepts, the challenger books it, as a group booking for both teams'
//  players (booking.php, ?challenge=), and everyone pays their share as usual.
//  After the game each captain says who won; the result counts only when both
//  say the same. Until then nothing counts; they can change their answer.
//  Team ranking: per district and sport, TEAM_POINTS for a win, draw or loss
//  from agreed results only; then wins; then level.
//  Every sport works the same way.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// Pure: both captains' answers -> the result, or 'pending' (someone has not
// answered) or 'disputed' (they disagree: nothing counts).
function challenge_result(?string $home, ?string $away): string {
    if ($home === null || $away === null) return 'pending';
    return $home === $away ? $home : 'disputed';
}

// Pure: a team's level from its members' levels (null if none has one).
function team_level(array $levels): ?int {
    $levels = array_values(array_filter($levels, fn($v) => $v !== null));
    return $levels ? (int)round(array_sum($levels) / count($levels)) : null;
}

// Pure: ranking rows ['points','wins','level','name'] -> ordered, with places.
function team_order(array $rows): array {
    usort($rows, fn($a, $b) => [$b['points'], $b['wins'], $b['level'] ?? 0, $a['name']] <=> [$a['points'], $a['wins'], $a['level'] ?? 0, $b['name']]);
    $place = 0; $prev = null;
    foreach ($rows as $i => &$r) {
        $key = $r['points'] . '/' . $r['wins'];
        if ($key !== $prev) $place = $i + 1;
        $r['place'] = $place;
        $prev = $key;
    }
    return $rows;
}

function team_find(mysqli $conn, int $teamId): ?array {
    $s = $conn->prepare("SELECT t.*, u.full_name AS captain_name FROM teams t JOIN users u ON u.user_id = t.captain_id WHERE t.team_id = ?");
    $s->bind_param("i", $teamId);
    $s->execute();
    return $s->get_result()->fetch_assoc() ?: null;
}

// [['user_id','first_name','status','level'], ...], captain first.
function team_members(mysqli $conn, array $t): array {
    $s = $conn->prepare("SELECT m.user_id, m.status, u.full_name FROM team_members m JOIN users u ON u.user_id = m.user_id
                         WHERE m.team_id = ? ORDER BY m.user_id = ? DESC, m.status = 'member' DESC, u.full_name");
    $s->bind_param("ii", $t['team_id'], $t['captain_id']);
    $s->execute();
    return array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'first_name' => first_name_of($r['full_name']), 'status' => $r['status'],
                                'level' => player_level($conn, (int)$r['user_id'], $t['sport'])['value'] ?? null],
                     $s->get_result()->fetch_all(MYSQLI_ASSOC));
}

function team_member_ids(mysqli $conn, int $teamId): array {
    $s = $conn->prepare("SELECT user_id FROM team_members WHERE team_id = ? AND status = 'member'");
    $s->bind_param("i", $teamId);
    $s->execute();
    return array_map('intval', array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id'));
}

function team_level_of(mysqli $conn, array $t): ?int {
    return team_level(array_map(fn($m) => $m['status'] === 'member' ? $m['level'] : null, team_members($conn, $t)));
}

// Teams this player is in (or invited to): [team + 'my_status'].
function my_teams(mysqli $conn, int $me): array {
    $s = $conn->prepare("SELECT t.team_id, m.status FROM team_members m JOIN teams t ON t.team_id = m.team_id WHERE m.user_id = ? ORDER BY t.sport, t.name");
    $s->bind_param("i", $me);
    $s->execute();
    $out = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $t = team_find($conn, (int)$r['team_id']);
        if ($t) $out[] = $t + ['my_status' => $r['status']];
    }
    return $out;
}

// Make a team; the captain is its first member. Returns [team_id, error].
function team_create(mysqli $conn, int $me, string $name, string $sport): array {
    $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, 40);
    if (mb_strlen($name) < 2) return [0, __('Give the team a name.')];
    if (!in_array($sport, SPORTS, true)) return [0, __('Choose a sport.')];
    $card = player_card($conn, $me);
    if (!$card || !$card['district']) return [0, __('Set your district on your player card first: a team plays for a district.')];
    if (!player_level($conn, $me, $sport)) return [0, __('Add :sport to your player card with your level first.', ['sport' => __($sport)])];
    if (count(array_filter(my_teams($conn, $me), fn($t) => $t['my_status'] === 'member')) >= TEAMS_PER_PLAYER) {
        return [0, __('You can be in :count teams at most.', ['count' => TEAMS_PER_PLAYER])];
    }
    $i = $conn->prepare("INSERT INTO teams (name, sport, district, captain_id) VALUES (?, ?, ?, ?)");
    $i->bind_param("sssi", $name, $sport, $card['district'], $me);
    $i->execute();
    $tid = (int)$conn->insert_id;
    $m = $conn->prepare("INSERT INTO team_members (team_id, user_id, status) VALUES (?, ?, 'member')");
    $m->bind_param("ii", $tid, $me);
    $m->execute();
    audit('team.created', ['team' => $tid, 'sport' => $sport]);
    return [$tid, ''];
}

// The captain invites a friend. Returns '' or why not.
function team_invite(mysqli $conn, array $t, int $me, int $friend): string {
    if ((int)$t['captain_id'] !== $me) return __('Only the captain can do that.');
    if (!are_friends($conn, $me, $friend) || blocked_between($conn, $me, $friend)) return __('You can invite your friends to a team.');
    if (count(team_members($conn, $t)) >= TEAM_MAX_MEMBERS) return __('A team has :count players at most.', ['count' => TEAM_MAX_MEMBERS]);
    $i = $conn->prepare("INSERT IGNORE INTO team_members (team_id, user_id, status) VALUES (?, ?, 'invited')");
    $i->bind_param("ii", $t['team_id'], $friend);
    $i->execute();
    if ($i->affected_rows) audit('team.invited', ['team' => (int)$t['team_id'], 'player' => $friend]);
    return '';
}

// A player answers a team invite, or leaves (the captain cannot leave).
function team_answer(mysqli $conn, array $t, int $me, bool $yes): void {
    $q = $conn->prepare($yes
        ? "UPDATE team_members SET status = 'member' WHERE team_id = ? AND user_id = ? AND status = 'invited'"
        : "DELETE FROM team_members WHERE team_id = ? AND user_id = ? AND user_id <> ?");
    $yes ? $q->bind_param("ii", $t['team_id'], $me) : $q->bind_param("iii", $t['team_id'], $me, $t['captain_id']);
    $q->execute();
}

// Teams the captain of $t may challenge: same sport, level within the band,
// not their own, nobody blocked between the captains. Nearest level first.
function challengeable_teams(mysqli $conn, array $t): array {
    $mine = team_level_of($conn, $t);
    if ($mine === null) return [];
    $s = $conn->prepare("SELECT team_id FROM teams WHERE sport = ? AND team_id <> ?");
    $s->bind_param("si", $t['sport'], $t['team_id']);
    $s->execute();
    $out = [];
    foreach (array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'team_id') as $id) {
        $o = team_find($conn, (int)$id);
        if (!$o || blocked_between($conn, (int)$t['captain_id'], (int)$o['captain_id'])) continue;
        if (count(team_member_ids($conn, (int)$o['team_id'])) < TEAM_MIN_MEMBERS) continue;
        $lvl = team_level_of($conn, $o);
        if ($lvl === null || !level_close($lvl, $mine)) continue;
        $out[] = $o + ['level' => $lvl, 'gap' => abs($lvl - $mine), 'same_district' => $o['district'] === $t['district']];
    }
    usort($out, fn($a, $b) => [!$a['same_district'], $a['gap'], $a['name']] <=> [!$b['same_district'], $b['gap'], $b['name']]);
    return $out;
}

// The captain of $t challenges $other. Returns [challenge_id, error].
function challenge_propose(mysqli $conn, array $t, int $me, int $otherId, int $courtId, string $date, string $start, string $end): array {
    if ((int)$t['captain_id'] !== $me) return [0, __('Only the captain can do that.')];
    if (count(team_member_ids($conn, (int)$t['team_id'])) < TEAM_MIN_MEMBERS) return [0, __('Your team needs at least :count players first.', ['count' => TEAM_MIN_MEMBERS])];
    $ok = array_values(array_filter(challengeable_teams($conn, $t), fn($o) => (int)$o['team_id'] === $otherId));
    if (!$ok) return [0, __('That team is not at a level close to yours.')];
    $c = $conn->prepare("SELECT court_id FROM courts WHERE court_id = ? AND sport_type = ? AND status = 'available' AND is_published = 1");
    $c->bind_param("is", $courtId, $t['sport']);
    $c->execute();
    if (!$c->get_result()->fetch_assoc()) return [0, __('Choose a :sport court.', ['sport' => __($t['sport'])])];
    $why = validate_slot($date, $start, $end);
    if ($why !== '') return [0, $why];
    $s = normalize_time($start); $e = slot_end($s, $end);      // past 24:00 after midnight
    // inside the court's opening hours, or the match could never be booked
    if (!hours_allow(court_week($conn, $courtId), $date, $s, $e)) return [0, hours_message(court_week($conn, $courtId), $date)];
    $i = $conn->prepare("INSERT INTO team_challenges (home_team_id, away_team_id, court_id, play_date, start_time, end_time) VALUES (?, ?, ?, ?, ?, ?)");
    $i->bind_param("iiisss", $t['team_id'], $otherId, $courtId, $date, $s, $e);
    $i->execute();
    $id = (int)$conn->insert_id;
    $o = $ok[0];
    $p = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
    $p->bind_param("i", $o['captain_id']);
    $p->execute();
    $vars = ['team' => $t['name'], 'when' => $date . ' ' . substr($s, 0, 5)];
    sms_notify((string)($p->get_result()->fetch_assoc()['phone'] ?? ''), in_both_langs(fn() => __('Wagti: :team challenges your team for :when. Open your team in Wagti to answer.', $vars)));
    audit('challenge.proposed', ['challenge' => $id, 'home' => (int)$t['team_id'], 'away' => $otherId]);
    return [$id, ''];
}

function challenge_find(mysqli $conn, int $id): ?array {
    $s = $conn->prepare("SELECT ch.*, c.name AS court_name, h.name AS home_name, h.captain_id AS home_captain, a.name AS away_name, a.captain_id AS away_captain, h.sport, h.district
                         FROM team_challenges ch JOIN courts c ON c.court_id = ch.court_id JOIN teams h ON h.team_id = ch.home_team_id JOIN teams a ON a.team_id = ch.away_team_id
                         WHERE ch.challenge_id = ?");
    $s->bind_param("i", $id);
    $s->execute();
    return $s->get_result()->fetch_assoc() ?: null;
}

// A team's challenges, newest first.
function team_challenges(mysqli $conn, int $teamId): array {
    $s = $conn->prepare("SELECT challenge_id FROM team_challenges WHERE home_team_id = ? OR away_team_id = ? ORDER BY play_date DESC, challenge_id DESC LIMIT 20");
    $s->bind_param("ii", $teamId, $teamId);
    $s->execute();
    return array_values(array_filter(array_map(fn($r) => challenge_find($conn, (int)$r['challenge_id']), $s->get_result()->fetch_all(MYSQLI_ASSOC))));
}

// The other captain accepts or declines; the challenger may cancel.
function challenge_answer(mysqli $conn, array $ch, int $me, string $action): string {
    if ($action === 'accept' || $action === 'decline') {
        if ((int)$ch['away_captain'] !== $me || $ch['status'] !== 'proposed') return __('That challenge is no longer waiting for you.');
        $st = $action === 'accept' ? 'accepted' : 'declined';
    } elseif ($action === 'cancel') {
        if ((int)$ch['home_captain'] !== $me || !in_array($ch['status'], ['proposed', 'accepted'], true) || $ch['booking_id']) return __('That challenge can no longer be cancelled here.');
        $st = 'cancelled';
    } else {
        return __('Something went wrong. Please try again.');
    }
    $u = $conn->prepare("UPDATE team_challenges SET status = ? WHERE challenge_id = ?");
    $u->bind_param("si", $st, $ch['challenge_id']);
    $u->execute();
    audit('challenge.' . $st, ['challenge' => (int)$ch['challenge_id']]);
    return '';
}

// Both teams' players, for the booking (the challenger's captain books it).
function challenge_players(mysqli $conn, array $ch): int {
    return count(team_member_ids($conn, (int)$ch['home_team_id'])) + count(team_member_ids($conn, (int)$ch['away_team_id']));
}

// booking.php, after the challenger's captain booked the accepted challenge.
function challenge_link_booking(mysqli $conn, int $challengeId, int $me, int $bookingId): void {
    // Only a booking of the challenge's own court and time counts as it.
    $u = $conn->prepare("UPDATE team_challenges ch JOIN teams h ON h.team_id = ch.home_team_id
                         JOIN bookings b ON b.booking_id = ? AND b.court_id = ch.court_id AND b.booking_date = ch.play_date
                                        AND b.start_time = ch.start_time AND b.end_time = ch.end_time
                         SET ch.booking_id = b.booking_id
                         WHERE ch.challenge_id = ? AND ch.status = 'accepted' AND ch.booking_id IS NULL AND h.captain_id = ?");
    $u->bind_param("iii", $bookingId, $challengeId, $me);
    $u->execute();
    if ($u->affected_rows) audit('challenge.booked', ['challenge' => $challengeId, 'booking' => $bookingId]);
}

// Has the game been played: booked, confirmed, and its time over?
function challenge_played(mysqli $conn, array $ch): bool {
    if (!$ch['booking_id']) return false;
    $s = $conn->prepare("SELECT COUNT(*) AS n FROM bookings WHERE booking_id = ? AND status = 'confirmed' AND TIMESTAMP(booking_date, end_time) <= NOW()");
    $s->bind_param("i", $ch['booking_id']);
    $s->execute();
    return (int)$s->get_result()->fetch_assoc()['n'] > 0;
}

// A captain says who won ('home', 'away' or 'draw'). The result counts once
// both say the same.
function challenge_report(mysqli $conn, array $ch, int $me, string $who): string {
    if (!in_array($who, ['home', 'away', 'draw'], true)) return __('Something went wrong. Please try again.');
    if (!challenge_played($conn, $ch)) return __('The result can be given once the game has been played.');
    $col = (int)$ch['home_captain'] === $me ? 'home' : ((int)$ch['away_captain'] === $me ? 'away' : null);
    if ($col === null) return __('Only the two captains can give the result.');
    $u = $conn->prepare($col === 'home'
        ? "UPDATE team_challenges SET home_report = ? WHERE challenge_id = ?"
        : "UPDATE team_challenges SET away_report = ? WHERE challenge_id = ?");
    $u->bind_param("si", $who, $ch['challenge_id']);
    $u->execute();
    $now = challenge_find($conn, (int)$ch['challenge_id']);
    $res = challenge_result($now['home_report'], $now['away_report']);
    $final = in_array($res, ['home', 'away', 'draw'], true) ? $res : null;
    $f = $conn->prepare("UPDATE team_challenges SET result = ?, status = IF(? IS NULL, status, 'played') WHERE challenge_id = ?");
    $f->bind_param("ssi", $final, $final, $ch['challenge_id']);
    $f->execute();
    audit('challenge.reported', ['challenge' => (int)$ch['challenge_id'], 'by' => $col, 'says' => $who, 'result' => $res]);
    return '';
}

// With migration 018: each captain gives the score; it counts once both give
// the same one (includes/leagues.php, result_give).
function challenge_report_score(mysqli $conn, array $ch, int $me, ?int $h, ?int $a): string {
    if ($h === null || $a === null) return __('Give both scores, as whole numbers.');
    if ($ch['status'] !== 'accepted') return __('This result is already settled.');
    if (!challenge_played($conn, $ch)) return __('The result can be given once the game has been played.');
    $side = (int)$ch['home_captain'] === $me ? 'home' : ((int)$ch['away_captain'] === $me ? 'away' : null);
    if ($side === null) return __('Only the two captains can give the result.');
    $st = result_give($conn, 'team_challenges', (int)$ch['challenge_id'], $side, $h, $a);
    audit('challenge.reported', ['challenge' => (int)$ch['challenge_id'], 'by' => $side, 'state' => $st['state']]);
    return '';
}

// The team ranking of a district in a sport.
function team_ranking(mysqli $conn, string $district, string $sport): array {
    $s = $conn->prepare("SELECT team_id, name FROM teams WHERE district = ? AND sport = ?");
    $s->bind_param("ss", $district, $sport);
    $s->execute();
    $rows = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
        $id = (int)$t['team_id'];
        $q = $conn->prepare("SELECT
                SUM((home_team_id = ? AND result = 'home') OR (away_team_id = ? AND result = 'away')) AS wins,
                SUM(result = 'draw') AS draws,
                SUM((home_team_id = ? AND result = 'away') OR (away_team_id = ? AND result = 'home')) AS losses
             FROM team_challenges WHERE (home_team_id = ? OR away_team_id = ?) AND result IS NOT NULL");
        $q->bind_param("iiiiii", $id, $id, $id, $id, $id, $id);
        $q->execute();
        $r = $q->get_result()->fetch_assoc();
        $w = (int)$r['wins']; $d = (int)$r['draws']; $l = (int)$r['losses'];
        if (function_exists('leagues_ready') && leagues_ready($conn)) {      // monthly tournament matches count too
            $m = $conn->prepare("SELECT
                    SUM((h.squad_id = ? AND m.result = 'home') OR (a.squad_id = ? AND m.result = 'away')) AS wins,
                    SUM(m.result = 'draw') AS draws,
                    SUM((h.squad_id = ? AND m.result = 'away') OR (a.squad_id = ? AND m.result = 'home')) AS losses
                 FROM tournament_matches m JOIN tournament_teams h ON h.team_id = m.home_entry JOIN tournament_teams a ON a.team_id = m.away_entry
                 WHERE (h.squad_id = ? OR a.squad_id = ?) AND m.status = 'played'");
            $m->bind_param("iiiiii", $id, $id, $id, $id, $id, $id);
            $m->execute();
            $lr = $m->get_result()->fetch_assoc();
            $w += (int)$lr['wins']; $d += (int)$lr['draws']; $l += (int)$lr['losses'];
        }
        if ($w + $d + $l === 0) continue;                     // a team appears once it has an agreed result
        $team = team_find($conn, $id);
        $rows[] = ['team_id' => $id, 'name' => $t['name'], 'wins' => $w, 'draws' => $d, 'losses' => $l,
                   'points' => $w * TEAM_POINTS['win'] + $d * TEAM_POINTS['draw'] + $l * TEAM_POINTS['loss'],
                   'level' => team_level_of($conn, $team)];
    }
    return array_slice(team_order($rows), 0, RANKING_SIZE);
}
