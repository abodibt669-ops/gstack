<?php
// ============================================================
//  includes/requests.php — «ناقصنا لاعب»: a team short of a player.
//
//  The organiser of a group booking that still has an open place posts the
//  position they need (need_player.php). The page lists free players
//  nearby who play that position: their card says so, they take invites,
//  their district is within NEARBY_KM of the court, they have no other
//  booking at that time, and they are not in the group already. The
//  organiser invites one (or a few, up to INVITES_PER_REQUEST); each gets a
//  text and a note on the site, opens the group link and pays their share
//  like any friend. Whoever pays first takes the place.
//
//  Off until migrations/009_player_requests.sql has run (after 005 and 008).
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function requests_ready(mysqli $conn): bool {
    return groups_ready($conn) && players_ready($conn)
        && schema_ready($conn, '009_player_requests.sql', ['team_requests', 'player_invites']);
}

function request_open(mysqli $conn, int $groupId): ?array {
    $stmt = $conn->prepare("SELECT * FROM team_requests WHERE group_id = ? AND status = 'open' ORDER BY request_id DESC LIMIT 1");
    $stmt->bind_param("i", $groupId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// Free players nearby for this group and position, best rated first.
function request_candidates(mysqli $conn, array $g, string $position): array {
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.full_name, u.phone, p.district, ps.level,
                (SELECT AVG(r.stars) FROM player_ratings r WHERE r.rated_id = u.user_id) AS avg_stars,
                (SELECT COUNT(DISTINCT r.rater_id) FROM player_ratings r WHERE r.rated_id = u.user_id) AS raters
         FROM player_sports ps
         JOIN player_profiles p ON p.user_id = ps.user_id
         JOIN users u ON u.user_id = ps.user_id
         WHERE ps.sport = ? AND ps.position = ? AND p.open_to_invites = 1 AND u.role = 'customer'
           AND u.user_id <> ?
           AND NOT EXISTS (SELECT 1 FROM group_shares s WHERE s.group_id = ? AND s.user_id = u.user_id AND s.status = 'paid')
           -- free at that time: no booking of their own, no paid share in another game then
           AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.user_id = u.user_id AND b.booking_date = ?
                             AND b.start_time < ? AND b.end_time > ? AND " . slot_busy('b') . ")
           AND NOT EXISTS (SELECT 1 FROM group_shares s2 JOIN booking_groups g2 ON g2.group_id = s2.group_id
                             JOIN bookings b2 ON b2.booking_id = g2.booking_id
                           WHERE s2.user_id = u.user_id AND s2.status = 'paid' AND b2.booking_date = ?
                             AND b2.start_time < ? AND b2.end_time > ? AND b2.status IN ('pending', 'confirmed'))
         LIMIT 200"
    );
    $stmt->bind_param("ssiissssss", $g['sport_type'], $position, $g['organizer_id'], $g['group_id'],
                      $g['booking_date'], $g['end_time'], $g['start_time'], $g['booking_date'], $g['end_time'], $g['start_time']);
    $stmt->execute();
    $courtDistrict = district_of($g['location']);
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $p) {
        if (function_exists('social_ready') && social_ready($conn) && blocked_between($conn, (int)$g['organizer_id'], (int)$p['user_id'])) continue;
        $km = district_km($courtDistrict, $p['district']);
        if ($courtDistrict !== null && ($km === null || $km > NEARBY_KM)) continue;
        $p['km'] = $km;
        $p['rating'] = (int)$p['raters'] >= RATING_MIN_SHOWN ? round((float)$p['avg_stars'], 1) : null;
        $out[] = $p;
    }
    usort($out, fn($a, $b) => [$b['rating'] ?? 0, $a['km'] ?? 0] <=> [$a['rating'] ?? 0, $b['km'] ?? 0]);
    return $out;
}

function request_invited(mysqli $conn, int $requestId): array {
    $stmt = $conn->prepare("SELECT user_id, status FROM player_invites WHERE request_id = ?");
    $stmt->bind_param("i", $requestId);
    $stmt->execute();
    return array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'status', 'user_id');
}

// Invites this player can still act on: sent, the group still collecting, a
// place still open, and they have not paid a share of it yet.
function invites_for_user(mysqli $conn, int $userId): array {
    $stmt = $conn->prepare(
        "SELECT i.invite_id, r.position, g.token, g.group_id, g.players, b.booking_date, b.start_time, b.end_time,
                c.name AS court_name, c.sport_type, u.full_name AS organizer
         FROM player_invites i
         JOIN team_requests r ON r.request_id = i.request_id
         JOIN booking_groups g ON g.group_id = r.group_id
         JOIN bookings b ON b.booking_id = g.booking_id
         JOIN courts c ON c.court_id = b.court_id
         JOIN users u ON u.user_id = b.user_id
         WHERE i.user_id = ? AND i.status = 'sent' AND r.status = 'open'
           AND b.status = 'pending' AND b.hold_until > NOW() AND g.pay_by > NOW()
           AND NOT EXISTS (SELECT 1 FROM group_shares s WHERE s.group_id = g.group_id AND s.user_id = i.user_id AND s.status = 'paid')
           AND (SELECT COALESCE(SUM(s.covers), 0) FROM group_shares s WHERE s.group_id = g.group_id AND s.status = 'paid') < g.players
         ORDER BY b.booking_date, b.start_time"
    );
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// The note at the top of every page while an invite is waiting.
function invites_notice_html(mysqli $conn, string $base): string {
    $items = '';
    foreach (invites_for_user($conn, (int)$_SESSION['user_id']) as $i) {
        $items .= view('partials/invite_notice_item.html', [
            'who'      => explode(' ', trim($i['organizer']))[0],
            'position' => position_label($i['sport_type'], $i['position']),
            'court'    => $i['court_name'],
            'date'     => $i['booking_date'],
            'time'     => time_range($i['start_time'], $i['end_time']),
            'url'      => $base . 'group.php?t=' . $i['token'],
            'decline'  => post_button($base . 'need_player.php', ['action' => 'decline', 'invite_id' => $i['invite_id']],
                                      __('No thanks'), 'btn btn-dark btn-sm'),
        ])->html;
    }
    return $items === '' ? '' : view('partials/invite_notice.html', ['items' => raw($items)])->html;
}
