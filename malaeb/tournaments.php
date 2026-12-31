<?php
// tournaments.php — the tournaments teams can still join.
require_once __DIR__ . '/bootstrap.php';

if (!tournaments_ready($conn)) redirect('courts.php');
if (leagues_ready($conn)) { league_schedule_due($conn); results_expire($conn); }
$rows = $conn->query(
    "SELECT t.*, t.tournament_id, t.name, t.play_date, t.start_time, t.end_time, t.team_size, t.max_teams, t.fee_halalas, t.register_by,
            c.name AS court_name, c.sport_type, c.location,
            (SELECT COUNT(*) FROM tournament_teams x WHERE x.tournament_id = t.tournament_id AND x.status = 'paid') AS paid
     FROM tournaments t JOIN courts c ON c.court_id = t.court_id
     WHERE t.status = 'open' AND " . tournament_listed_sql() . "
     ORDER BY t.play_date, t.start_time LIMIT 50"
)->fetch_all(MYSQLI_ASSOC);
$cards = '';
foreach ($rows as $t) {
    $cards .= view('partials/tournament_card.html', [
        'id' => (int)$t['tournament_id'], 'name' => $t['name'], 'sport' => $t['sport_type'], 'sport_label' => __($t['sport_type']),
        'court' => $t['court_name'], 'location' => $t['location'],
        'date' => ($t['kind'] ?? 'day') === 'monthly' ? __('Monthly district tournament') . ' · ' . __((string)$t['district']) . ' · ' . month_label((string)$t['league_month']) : $t['play_date'],
        'time' => time_range($t['start_time'], $t['end_time']),
        'teams' => __(':paid of :max teams', ['paid' => (int)$t['paid'], 'max' => (int)$t['max_teams']]),
        'size' => __(':count a side', ['count' => (int)$t['team_size']]),
        'fee' => halalas_label((int)$t['fee_halalas']),
        'open' => new DateTimeImmutable($t['register_by']) > new DateTimeImmutable() && (int)$t['paid'] < (int)$t['max_teams']
            ? __('Registration open') : __('Registration closed'),
    ])->html;
}
render_page('Tournaments', view('tournaments.html', [
    'alerts' => take_flash(),
    'cards' => raw($cards ?: '<p class="muted">' . e(__('No tournaments open right now. Check back soon.')) . '</p>'),
]));
