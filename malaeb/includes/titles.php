<?php
// ============================================================
//  includes/titles.php — titles on the player card, only from Wagti's own
//  records: games played, teammates' ratings, missed games, tournaments.
//
//  - Player of the month: the best overall from teammates' ratings last month
//    among the players of the same district in a sport, from at least
//    RATING_MIN_SHOWN different players that month.
//  - Never misses a match: at least TITLE_RELIABLE_GAMES games in the last
//    TITLE_RELIABLE_DAYS days, and not one missed. A game counts as missed when
//    two players of it say so after the game (rate.php), or the only other
//    player does.
//  - Champion: in the team that won a monthly district tournament (its agreed
//    results, includes/leagues.php).
//  - Played the most: the most games in the district last month (at least
//    TITLE_ACTIVE_MIN).
//  Nothing is typed in or bought. A title is worked out again on every view,
//  so it goes when the data no longer backs it.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function titles_ready(mysqli $conn): bool {
    return leagues_ready($conn) && skills_ready($conn);
}

// Pure: a missed game counts when two others say so, or the only other player does.
function no_show_counts(int $reporters, int $otherPlayers): bool {
    return $reporters > 0 && $reporters >= min(2, max(1, $otherPlayers));
}

// Pure: last month's [first day, first day of this month, 'YYYY-MM'].
function last_month(DateTimeImmutable $now): array {
    $start = $now->modify('first day of last month')->setTime(0, 0);
    return [$start->format('Y-m-d'), $now->modify('first day of this month')->format('Y-m-d'), $start->format('Y-m')];
}

function no_show_counted(mysqli $conn, int $bookingId, int $userId): bool {
    $s = $conn->prepare("SELECT COUNT(DISTINCT reporter_id) AS n FROM match_no_shows WHERE booking_id = ? AND player_id = ?");
    $s->bind_param("ii", $bookingId, $userId);
    $s->execute();
    $n = (int)$s->get_result()->fetch_assoc()['n'];
    return $n > 0 && no_show_counts($n, count(booking_players($conn, $bookingId)) - 1);
}

// The games a player was in (a match point was given) between two dates:
// [booking_id => missed?].
function games_between(mysqli $conn, int $userId, string $from, string $to): array {
    $s = $conn->prepare("SELECT b.booking_id FROM player_points pp JOIN bookings b ON b.booking_id = pp.booking_id
                         WHERE pp.user_id = ? AND pp.reason = 'match' AND b.booking_date >= ? AND b.booking_date < ?");
    $s->bind_param("iss", $userId, $from, $to);
    $s->execute();
    $out = [];
    foreach (array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'booking_id') as $bid) $out[(int)$bid] = no_show_counted($conn, (int)$bid, $userId);
    return $out;
}

// Titles for a card: [['key', 'label', 'detail'], ...].
function player_titles(mysqli $conn, int $userId, ?DateTimeImmutable $now = null): array {
    if (!titles_ready($conn)) return [];
    $now ??= new DateTimeImmutable();
    [$from, $to, $ym] = last_month($now);
    $card = player_card($conn, $userId);
    if (!$card) return [];
    points_award_matches($conn);
    $out = [];

    // Player of the month, per sport, in the player's district.
    if ($card['district']) {
        $s = $conn->prepare("SELECT r.rated_id, r.sport, AVG(r.score) AS avg, COUNT(DISTINCT r.rater_id) AS raters
                             FROM player_skill_ratings r JOIN player_profiles p ON p.user_id = r.rated_id
                             WHERE p.district = ? AND r.created_at >= ? AND r.created_at < ?
                             GROUP BY r.rated_id, r.sport HAVING raters >= ?");
        $min = RATING_MIN_SHOWN;
        $s->bind_param("sssi", $card['district'], $from, $to, $min);
        $s->execute();
        $best = [];
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $k = [(float)$r['avg'], (int)$r['raters'], -(int)$r['rated_id']];
            if (!isset($best[$r['sport']]) || $k > $best[$r['sport']]['k']) $best[$r['sport']] = ['k' => $k, 'id' => (int)$r['rated_id'], 'avg' => (float)$r['avg']];
        }
        foreach ($best as $sport => $b) {
            if ($b['id'] === $userId) {
                $out[] = ['key' => 'month', 'label' => __('Player of the month'),
                          'detail' => __(':sport · :month · overall :n', ['sport' => __($sport), 'month' => month_label($ym), 'n' => skill_value($b['avg'])])];
            }
        }
    }

    // Never misses a match.
    $g = games_between($conn, $userId, $now->modify('-' . TITLE_RELIABLE_DAYS . ' days')->format('Y-m-d'), $now->modify('+1 day')->format('Y-m-d'));
    if (count($g) >= TITLE_RELIABLE_GAMES && !in_array(true, $g, true)) {
        $out[] = ['key' => 'reliable', 'label' => __('Never misses a match'),
                  'detail' => __(':count games in :days days, none missed', ['count' => count($g), 'days' => TITLE_RELIABLE_DAYS])];
    }

    // Champion: the latest monthly tournament their team won.
    $c = $conn->prepare("SELECT DISTINCT t.tournament_id FROM tournaments t JOIN tournament_teams x ON x.tournament_id = t.tournament_id
                         JOIN team_members m ON m.team_id = x.squad_id AND m.status = 'member'
                         WHERE t.kind = 'monthly' AND t.status = 'open' AND m.user_id = ? AND x.status = 'paid'
                         ORDER BY t.league_month DESC LIMIT 6");
    $c->bind_param("i", $userId);
    $c->execute();
    foreach (array_column($c->get_result()->fetch_all(MYSQLI_ASSOC), 'tournament_id') as $tid) {
        $t = tournament_find($conn, (int)$tid);
        $won = $t ? league_champions($conn, $t) : [];
        if (!$won) continue;
        $sq = $conn->prepare("SELECT x.team_name FROM tournament_teams x JOIN team_members m ON m.team_id = x.squad_id AND m.status = 'member' AND m.user_id = ? WHERE x.team_id = ?");
        foreach ($won as $entry) {
            $sq->bind_param("ii", $userId, $entry);
            $sq->execute();
            $name = $sq->get_result()->fetch_assoc()['team_name'] ?? null;
            if ($name !== null) {
                $out[] = ['key' => 'champion', 'label' => __('Champion'),
                          'detail' => implode(' · ', [$name, $t['name'], month_label((string)$t['league_month'])])];
                break 2;
            }
        }
    }

    // Played the most in the district last month.
    if ($card['district']) {
        $a = $conn->prepare("SELECT pp.user_id, COUNT(*) AS n FROM player_points pp JOIN bookings b ON b.booking_id = pp.booking_id
                             JOIN player_profiles p ON p.user_id = pp.user_id
                             WHERE pp.reason = 'match' AND p.district = ? AND b.booking_date >= ? AND b.booking_date < ?
                             GROUP BY pp.user_id ORDER BY n DESC");
        $a->bind_param("sss", $card['district'], $from, $to);
        $a->execute();
        $rows = $a->get_result()->fetch_all(MYSQLI_ASSOC);
        $top = (int)($rows[0]['n'] ?? 0);
        $mine = count(games_between($conn, $userId, $from, $to));
        if ($top >= TITLE_ACTIVE_MIN && in_array($userId, array_map('intval', array_column(array_filter($rows, fn($r) => (int)$r['n'] === $top), 'user_id')), true)) {
            $out[] = ['key' => 'active', 'label' => __('Played the most'),
                      'detail' => __(':count games in :district in :month', ['count' => $mine, 'district' => __($card['district']), 'month' => month_label($ym)])];
        }
    }
    return $out;
}
