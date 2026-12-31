<?php
// ============================================================
//  includes/social.php — getting to know other players, around sport.
//
//  Friends: only players who have played together (a confirmed match that
//  is over, both in it) can ask to be friends, and the other must say yes.
//  Friends can invite each other to a game of theirs that still has places,
//  and to a team (includes/teams.php).
//  Players near you: players in your district or nearby who take invites,
//  at a level close to yours in a sport (includes/matches.php, player_level).
//  Block: no friend request, invite, team invite or challenge between the
//  two, and neither appears in the other's lists. Report: a note for the
//  admin (admin/reports.php).
//  What anyone sees of another player: first name, district, sport, level,
//  position and their card. Never a phone number, family name or email.
//
//  Off until migrations/017_friends_teams_challenges.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function social_ready(mysqli $conn): bool {
    return matches_ready($conn) && requests_ready($conn)
        && schema_ready($conn, '017_friends_teams_challenges.sql', ['friendships', 'player_blocks', 'player_reports', 'teams', 'team_members', 'team_challenges']);
}

// Pure: a pair's row key, lower id first.
function friend_pair(int $a, int $b): array {
    return [min($a, $b), max($a, $b)];
}

function first_name_of(string $full): string {
    return explode(' ', trim($full))[0];
}

// Is either blocking the other?
function blocked_between(mysqli $conn, int $a, int $b): bool {
    $s = $conn->prepare("SELECT COUNT(*) AS n FROM player_blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)");
    $s->bind_param("iiii", $a, $b, $b, $a);
    $s->execute();
    return (int)$s->get_result()->fetch_assoc()['n'] > 0;
}

// Everyone this player blocked, or who blocked them: never shown to each other.
function blocked_ids(mysqli $conn, int $me): array {
    $s = $conn->prepare("SELECT blocked_id AS id FROM player_blocks WHERE blocker_id = ? UNION SELECT blocker_id FROM player_blocks WHERE blocked_id = ?");
    $s->bind_param("ii", $me, $me);
    $s->execute();
    return array_map('intval', array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
}

// Players this one played with: a confirmed match, over, both in it (the
// booker or a paid share). Most recent first.
function played_with(mysqli $conn, int $me, int $limit = 30): array {
    $s = $conn->prepare(
        "SELECT x.user_id, MAX(x.played) AS last FROM (
            SELECT s2.user_id, b.booking_date AS played FROM bookings b
              JOIN booking_groups g ON g.booking_id = b.booking_id
              JOIN group_shares s1 ON s1.group_id = g.group_id AND s1.status = 'paid' AND s1.user_id = ?
              JOIN group_shares s2 ON s2.group_id = g.group_id AND s2.status = 'paid' AND s2.user_id <> ?
             WHERE b.status = 'confirmed' AND TIMESTAMP(b.booking_date, b.end_time) <= NOW()
            UNION ALL
            SELECT b.user_id, b.booking_date FROM bookings b
              JOIN booking_groups g ON g.booking_id = b.booking_id
              JOIN group_shares s1 ON s1.group_id = g.group_id AND s1.status = 'paid' AND s1.user_id = ?
             WHERE b.status = 'confirmed' AND b.user_id <> ? AND TIMESTAMP(b.booking_date, b.end_time) <= NOW()
         ) x JOIN users u ON u.user_id = x.user_id AND u.role = 'customer'
         GROUP BY x.user_id ORDER BY last DESC LIMIT ?"
    );
    $s->bind_param("iiiii", $me, $me, $me, $me, $limit);
    $s->execute();
    return $s->get_result()->fetch_all(MYSQLI_ASSOC);
}

function have_played_together(mysqli $conn, int $a, int $b): bool {
    return in_array($b, array_map('intval', array_column(played_with($conn, $a, 500), 'user_id')), true);
}

// 'friends' | 'sent' (I asked) | 'received' (they asked) | null.
function friend_state(mysqli $conn, int $me, int $other): ?string {
    [$lo, $hi] = friend_pair($me, $other);
    $s = $conn->prepare("SELECT status, requested_by FROM friendships WHERE user_low = ? AND user_high = ?");
    $s->bind_param("ii", $lo, $hi);
    $s->execute();
    $r = $s->get_result()->fetch_assoc();
    if (!$r) return null;
    if ($r['status'] === 'accepted') return 'friends';
    return (int)$r['requested_by'] === $me ? 'sent' : 'received';
}

// Ask to be friends. Returns '' or why not.
function friend_request(mysqli $conn, int $me, int $other): string {
    if ($me === $other || blocked_between($conn, $me, $other)) return __('You cannot add this player.');
    if (!have_played_together($conn, $me, $other)) return __('You can add players as friends once you have played together.');
    $state = friend_state($conn, $me, $other);
    if ($state === 'received') return friend_answer($conn, $me, $other, true);
    if ($state !== null) return '';
    [$lo, $hi] = friend_pair($me, $other);
    $i = $conn->prepare("INSERT IGNORE INTO friendships (user_low, user_high, requested_by) VALUES (?, ?, ?)");
    $i->bind_param("iii", $lo, $hi, $me);
    $i->execute();
    audit('friend.requested', ['to' => $other]);
    return '';
}

// Say yes or no to a request this player received.
function friend_answer(mysqli $conn, int $me, int $other, bool $yes): string {
    if (friend_state($conn, $me, $other) !== 'received') return __('That request is no longer waiting.');
    [$lo, $hi] = friend_pair($me, $other);
    $q = $conn->prepare($yes
        ? "UPDATE friendships SET status = 'accepted', accepted_at = NOW() WHERE user_low = ? AND user_high = ? AND status = 'pending'"
        : "DELETE FROM friendships WHERE user_low = ? AND user_high = ? AND status = 'pending'");
    $q->bind_param("ii", $lo, $hi);
    $q->execute();
    audit($yes ? 'friend.accepted' : 'friend.declined', ['with' => $other]);
    return '';
}

// End a friendship or withdraw a request.
function friend_remove(mysqli $conn, int $me, int $other): void {
    [$lo, $hi] = friend_pair($me, $other);
    $d = $conn->prepare("DELETE FROM friendships WHERE user_low = ? AND user_high = ?");
    $d->bind_param("ii", $lo, $hi);
    $d->execute();
}

// ['friends' => [...], 'received' => [...], 'sent' => [...]], each [user_id, first_name].
function friend_lists(mysqli $conn, int $me): array {
    $s = $conn->prepare(
        "SELECT IF(f.user_low = ?, f.user_high, f.user_low) AS user_id, f.status, f.requested_by, u.full_name
         FROM friendships f JOIN users u ON u.user_id = IF(f.user_low = ?, f.user_high, f.user_low)
         WHERE f.user_low = ? OR f.user_high = ? ORDER BY u.full_name"
    );
    $s->bind_param("iiii", $me, $me, $me, $me);
    $s->execute();
    $out = ['friends' => [], 'received' => [], 'sent' => []];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $row = ['user_id' => (int)$r['user_id'], 'first_name' => first_name_of($r['full_name'])];
        $out[$r['status'] === 'accepted' ? 'friends' : ((int)$r['requested_by'] === $me ? 'sent' : 'received')][] = $row;
    }
    return $out;
}

function are_friends(mysqli $conn, int $a, int $b): bool {
    return friend_state($conn, $a, $b) === 'friends';
}

function block_player(mysqli $conn, int $me, int $other): void {
    if ($me === $other) return;
    $i = $conn->prepare("INSERT IGNORE INTO player_blocks (blocker_id, blocked_id) VALUES (?, ?)");
    $i->bind_param("ii", $me, $other);
    $i->execute();
    friend_remove($conn, $me, $other);
    // Pending team invites between them go too.
    $t = $conn->prepare("DELETE m FROM team_members m JOIN teams t ON t.team_id = m.team_id
                         WHERE m.status = 'invited' AND ((t.captain_id = ? AND m.user_id = ?) OR (t.captain_id = ? AND m.user_id = ?))");
    $t->bind_param("iiii", $me, $other, $other, $me);
    $t->execute();
    audit('player.blocked', ['blocked' => $other]);
}

function unblock_player(mysqli $conn, int $me, int $other): void {
    $d = $conn->prepare("DELETE FROM player_blocks WHERE blocker_id = ? AND blocked_id = ?");
    $d->bind_param("ii", $me, $other);
    $d->execute();
}

function blocked_list(mysqli $conn, int $me): array {
    $s = $conn->prepare("SELECT b.blocked_id AS user_id, u.full_name FROM player_blocks b JOIN users u ON u.user_id = b.blocked_id WHERE b.blocker_id = ?");
    $s->bind_param("i", $me);
    $s->execute();
    return array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'first_name' => first_name_of($r['full_name'])], $s->get_result()->fetch_all(MYSQLI_ASSOC));
}

function report_player(mysqli $conn, int $me, int $other, string $reason, string $note): string {
    if ($me === $other || !isset(REPORT_REASONS[$reason])) return __('Choose a reason from the list.');
    $note = mb_substr(trim(preg_replace('/\s+/u', ' ', $note)), 0, 300) ?: null;
    $i = $conn->prepare("INSERT INTO player_reports (reporter_id, reported_id, reason, note) VALUES (?, ?, ?, ?)");
    $i->bind_param("iiss", $me, $other, $reason, $note);
    $i->execute();
    audit('player.reported', ['reported' => $other, 'reason' => $reason]);
    return '';
}

// Players near this one at a close level in a sport: same or nearby district
// (NEARBY_KM), open to invites, the sport on their card, level within
// OPEN_MATCH_BAND. Closest level first.
function players_near(mysqli $conn, int $me, string $sport, int $limit = 20): array {
    $mine = player_level($conn, $me, $sport);
    $card = player_card($conn, $me);
    if (!$mine || !$card || !$card['district']) return [];
    $hidden = blocked_ids($conn, $me);
    $s = $conn->prepare(
        "SELECT u.user_id, u.full_name, p.district, ps.position FROM player_sports ps
         JOIN player_profiles p ON p.user_id = ps.user_id JOIN users u ON u.user_id = ps.user_id AND u.role = 'customer'
         WHERE ps.sport = ? AND p.open_to_invites = 1 AND u.user_id <> ? LIMIT 300"
    );
    $s->bind_param("si", $sport, $me);
    $s->execute();
    $out = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (in_array((int)$r['user_id'], $hidden, true)) continue;
        $km = $r['district'] === $card['district'] ? 0.0 : district_km($card['district'], $r['district']);
        if ($km === null || $km > NEARBY_KM) continue;
        $lvl = player_level($conn, (int)$r['user_id'], $sport);
        if (!$lvl || !level_close($lvl['value'], $mine['value'])) continue;
        $out[] = ['user_id' => (int)$r['user_id'], 'first_name' => first_name_of($r['full_name']), 'district' => $r['district'],
                  'position' => $r['position'], 'level' => $lvl, 'gap' => abs($lvl['value'] - $mine['value']), 'km' => $km];
    }
    usort($out, fn($a, $b) => [$a['gap'], $a['km'], $a['first_name']] <=> [$b['gap'], $b['km'], $b['first_name']]);
    return array_slice($out, 0, $limit);
}

// This player's own group bookings still taking players (to invite someone to).
function my_open_games(mysqli $conn, int $me): array {
    $s = $conn->prepare(
        "SELECT g.group_id FROM booking_groups g JOIN bookings b ON b.booking_id = g.booking_id
         WHERE b.user_id = ? AND b.status = 'pending' AND b.hold_until > NOW() AND g.pay_by > NOW() ORDER BY b.booking_date, b.start_time LIMIT 10"
    );
    $s->bind_param("i", $me);
    $s->execute();
    $out = [];
    foreach (array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'group_id') as $gid) {
        $g = group_find($conn, 'group', (int)$gid);
        $n = group_counts($conn, (int)$gid);
        if ($g && (int)$g['players'] - $n['paid'] - $n['paying'] > 0) $out[] = $g;
    }
    return $out;
}

// Invite a friend (or a player nearby) to one of my games with places open:
// the same invite as «ناقصنا لاعب» (a text and a note on their screen).
function invite_to_game(mysqli $conn, int $me, int $other, int $groupId): string {
    if (blocked_between($conn, $me, $other)) return __('You cannot invite this player.');
    $g = null;
    foreach (my_open_games($conn, $me) as $x) if ((int)$x['group_id'] === $groupId) $g = $x;
    if (!$g) return __('That game is no longer taking players.');
    if (group_user_share($conn, $groupId, $other)) return __('That player is already in this game.');
    $req = request_open($conn, $groupId);
    if (!$req) {
        $pos = array_column(player_card($conn, $other)['sports'] ?? [], 'position', 'sport')[$g['sport_type']] ?? array_key_first(PLAYER_POSITIONS[$g['sport_type']]);
        $i = $conn->prepare("INSERT INTO team_requests (group_id, position) VALUES (?, ?)");
        $i->bind_param("is", $groupId, $pos);
        $i->execute();
        $req = request_open($conn, $groupId);
    }
    $ins = $conn->prepare("INSERT IGNORE INTO player_invites (request_id, user_id) VALUES (?, ?)");
    $ins->bind_param("ii", $req['request_id'], $other);
    $ins->execute();
    if ($ins->affected_rows) {
        $p = $conn->prepare("SELECT phone FROM users WHERE user_id = ?");
        $p->bind_param("i", $other);
        $p->execute();
        $vars = ['who' => first_name_of($g['organizer_name']), 'sport' => '', 'court' => $g['court_name'], 'when' => $g['booking_date'] . ' ' . substr($g['start_time'], 0, 5)];
        $sport = $g['sport_type'];
        sms_notify((string)($p->get_result()->fetch_assoc()['phone'] ?? ''), in_both_langs(fn() => __('Wagti: :who invites you to play :sport at :court, :when. Open Wagti to join and pay your share.',
            array_merge($vars, ['sport' => __($sport)]))));
        audit('friend.invited_to_game', ['group' => $groupId, 'player' => $other]);
    }
    return '';
}
