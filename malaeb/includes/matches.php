<?php
// ============================================================
//  includes/matches.php — open matches by level, and the district ranking.
//
//  Both use the rating other players give after playing together (the six
//  skills, includes/players.php).
//
//  A player's level in a sport (player_level()):
//    - their overall number there, once RATING_MIN_SHOWN people rated them;
//    - until then, the level on their own card (LEVEL_FROM_CARD: beginner 40,
//      intermediate 60, advanced 80), so a new player can still join, at
//      the level they say;
//    - nothing if the sport is not on their card: they add it first.
//
//  Open match: a group booking (includes/groups.php) still collecting, whose
//  organiser opened it. Its places are then listed on open_matches.php for
//  players whose level is within OPEN_MATCH_BAND of the organiser's (taken
//  when they opened it). Joining is paying a share, as with the group link;
//  the link itself is never shown on the list. "Need a player" (inviting
//  someone nearby) fills the same places.
//
//  District ranking: players of one district, in one sport, with enough
//  ratings and who chose to appear (player_profiles.show_in_ranking), by
//  their overall number.
//
//  Off until migrations/016_open_matches_and_ranking.sql has run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function matches_ready(mysqli $conn): bool {
    return groups_ready($conn) && players_ready($conn) && skills_ready($conn)
        && schema_ready($conn, '016_open_matches_and_ranking.sql', ['booking_groups.open_level', 'player_profiles.show_in_ranking']);
}

// ['value' => 1-99, 'from' => 'rating'|'card'], or null.
function player_level(mysqli $conn, int $userId, string $sport): ?array {
    $sk = player_skills($conn, $userId, $sport);
    $o  = card_overall($sk['values'], $sk['raters']);
    if ($o !== null) return ['value' => $o, 'from' => 'rating'];
    $s = $conn->prepare("SELECT level FROM player_sports WHERE user_id = ? AND sport = ?");
    $s->bind_param("is", $userId, $sport);
    $s->execute();
    $lvl = $s->get_result()->fetch_assoc()['level'] ?? null;
    return $lvl && isset(LEVEL_FROM_CARD[$lvl]) ? ['value' => LEVEL_FROM_CARD[$lvl], 'from' => 'card'] : null;
}

// Pure: may a player at $level join a match opened at $matchLevel?
function level_close(int $level, int $matchLevel, int $band = OPEN_MATCH_BAND): bool {
    return abs($level - $matchLevel) <= $band;
}

function level_range(int $matchLevel, int $band = OPEN_MATCH_BAND): array {
    return [max(1, $matchLevel - $band), min(99, $matchLevel + $band)];
}

// The organiser opens (or closes) their group booking to players at their level.
// Returns '' or a reason it could not.
function open_match_set(mysqli $conn, array $g, int $userId, bool $open): string {
    if ((int)$g['organizer_id'] !== $userId) return __('Only the organiser can do that.');
    if (!$open) {
        $u = $conn->prepare("UPDATE booking_groups SET open_level = NULL, opened_at = NULL WHERE group_id = ?");
        $u->bind_param("i", $g['group_id']);
        $u->execute();
        audit('match.closed', ['group' => (int)$g['group_id']]);
        return '';
    }
    if (group_stage($g, new DateTimeImmutable()) !== 'collecting') return __('This group booking is no longer taking players.');
    $lvl = player_level($conn, $userId, $g['sport_type']);
    if (!$lvl) return __('Add :sport to your player card with your level first, so the match can be matched to it.', ['sport' => __($g['sport_type'])]);
    $u = $conn->prepare("UPDATE booking_groups SET open_level = ?, opened_at = NOW() WHERE group_id = ?");
    $u->bind_param("ii", $lvl['value'], $g['group_id']);
    $u->execute();
    audit('match.opened', ['group' => (int)$g['group_id'], 'level' => $lvl['value'], 'from' => $lvl['from']]);
    return '';
}

// Open matches still taking players, soonest first.
function open_matches(mysqli $conn, ?string $sport = null): array {
    $s = $conn->prepare(
        "SELECT g.group_id FROM booking_groups g JOIN bookings b ON b.booking_id = g.booking_id JOIN courts c ON c.court_id = b.court_id
         WHERE g.open_level IS NOT NULL AND b.status = 'pending' AND b.hold_until > NOW() AND g.pay_by > NOW()
           AND (? = '' OR c.sport_type = ?)
         ORDER BY b.booking_date, b.start_time LIMIT 50"
    );
    $sp = $sport ?? '';
    $s->bind_param("ss", $sp, $sp);
    $s->execute();
    $out = [];
    foreach (array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'group_id') as $gid) {
        $g = group_find($conn, 'group', (int)$gid);
        if (!$g) continue;
        if (isset($_SESSION['user_id']) && function_exists('social_ready') && social_ready($conn)
            && blocked_between($conn, (int)$g['organizer_id'], (int)$_SESSION['user_id'])) continue;     // hidden from each other
        $n = group_counts($conn, (int)$gid);
        $g['open_places'] = max(0, (int)$g['players'] - $n['paid'] - $n['paying']);
        if ($g['open_places'] > 0) $out[] = $g;
    }
    return $out;
}

// Why this player may not join this open match, or '' if they may.
function open_match_refusal(mysqli $conn, array $g, int $userId): string {
    if ((int)$g['organizer_id'] === $userId) return __('This is your match.');
    if (function_exists('social_ready') && social_ready($conn) && blocked_between($conn, (int)$g['organizer_id'], $userId)) return __('This match is not open to you.');
    $mine = group_user_share($conn, (int)$g['group_id'], $userId);
    if ($mine && $mine['status'] === 'paid') return __('You are in this match.');
    $lvl = player_level($conn, $userId, $g['sport_type']);
    if (!$lvl) return __('Add :sport to your player card with your level to join.', ['sport' => __($g['sport_type'])]);
    [$lo, $hi] = level_range((int)$g['open_level']);
    if (!level_close($lvl['value'], (int)$g['open_level'])) {
        return __('For levels :lo to :hi. Yours is :level.', ['lo' => $lo, 'hi' => $hi, 'level' => $lvl['value']]);
    }
    return '';
}

// ---------------------------------------------------------------
//  The district ranking
// ---------------------------------------------------------------

// Players of a district in a sport, best first: [['user_id','first_name',
// 'position','overall','raters'], ...]. Only those with enough ratings who
// chose to appear.
function district_ranking(mysqli $conn, string $district, string $sport, int $limit = RANKING_SIZE): array {
    $s = $conn->prepare(
        "SELECT u.user_id, u.full_name, ps.position FROM player_profiles p
         JOIN users u ON u.user_id = p.user_id AND u.role = 'customer'
         LEFT JOIN player_sports ps ON ps.user_id = p.user_id AND ps.sport = ?
         WHERE p.district = ? AND p.show_in_ranking = 1
           AND p.user_id IN (SELECT rated_id FROM player_skill_ratings WHERE sport = ?)"
    );
    $s->bind_param("sss", $sport, $district, $sport);
    $hidden = isset($_SESSION['user_id']) && function_exists('social_ready') && social_ready($conn) ? blocked_ids($conn, (int)$_SESSION['user_id']) : [];
    $s->execute();
    $rows = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (in_array((int)$r['user_id'], $hidden, true)) continue;
        $sk = player_skills($conn, (int)$r['user_id'], $sport);
        $o  = card_overall($sk['values'], $sk['raters']);
        if ($o === null) continue;
        $rows[] = ['user_id' => (int)$r['user_id'], 'first_name' => explode(' ', trim($r['full_name']))[0],
                   'position' => $r['position'], 'overall' => $o, 'raters' => $sk['raters']];
    }
    return array_slice(ranking_order($rows), 0, $limit);
}

// Pure: best overall first; on a tie, the one more people rated; then by
// name, so the order never jumps about. Each row gets its place (ties share it).
function ranking_order(array $rows): array {
    usort($rows, fn($a, $b) => [$b['overall'], $b['raters'], $a['first_name']] <=> [$a['overall'], $a['raters'], $b['first_name']]);
    $place = 0; $prev = null;
    foreach ($rows as $i => &$r) {
        if ($prev === null || $r['overall'] !== $prev) $place = $i + 1;
        $r['place'] = $place;
        $prev = $r['overall'];
    }
    return $rows;
}
