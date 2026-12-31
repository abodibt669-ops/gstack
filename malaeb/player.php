<?php
// player.php — a player card. player.php is your own (and edits it);
// player.php?id=N is someone else's, as other players see it
// (the list of what shows is at the top of includes/players.php).
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/photos.php';
requireLogin();

if (!players_ready($conn)) redirect('my_bookings.php');
$me = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? $me);
$own = $id === $me;
$details = card_details_ready($conn);
points_award_matches($conn);
$error = '';

if (isPost() && $own) {
    csrf_check();
    $district = input($_POST, 'district');
    $district = array_key_exists($district, DISTRICTS) ? $district : null;
    $open = !empty($_POST['open_to_invites']) ? 1 : 0;

    // The fuller card: photo, strong side, a line about yourself, and which of
    // them other players see. (No age: the card never asks for it.)
    $old = player_card($conn, $me);
    $photo = $old['photo'] ?? null; $newPhoto = null;
    $side = null; $bio = null;
    if ($details) {
        [$newPhoto, $error] = photo_from_upload($_FILES['photo'] ?? null);
        if ($newPhoto) $photo = $newPhoto;
        elseif (!empty($_POST['remove_photo'])) $photo = null;
        $side = isset(PLAYER_SIDES[input($_POST, 'preferred_side')]) ? input($_POST, 'preferred_side') : null;
        $bio  = card_bio(input($_POST, 'bio'));
    }

    if ($error === '') {
        $conn->begin_transaction();
        try {
            $p = $conn->prepare("INSERT INTO player_profiles (user_id, district, open_to_invites) VALUES (?, ?, ?)
                                 ON DUPLICATE KEY UPDATE district = VALUES(district), open_to_invites = VALUES(open_to_invites)");
            $p->bind_param("isi", $me, $district, $open);
            $p->execute();
            if (matches_ready($conn)) {
                $rk = !empty($_POST['show_in_ranking']) ? 1 : 0;
                $q = $conn->prepare("UPDATE player_profiles SET show_in_ranking = ? WHERE user_id = ?");
                $q->bind_param("ii", $rk, $me);
                $q->execute();
            }
            if ($details) {
                $show = array_map(fn($k) => !empty($_POST['show_' . $k]) ? 1 : 0, ['photo' => 'photo', 'side' => 'side', 'bio' => 'bio']);
                $u = $conn->prepare("UPDATE player_profiles SET photo = ?, preferred_side = ?, bio = ?,
                                            show_photo = ?, show_side = ?, show_bio = ? WHERE user_id = ?");
                $u->bind_param("sssiiii", $photo, $side, $bio, $show['photo'], $show['side'], $show['bio'], $me);
                $u->execute();
            }
            $d = $conn->prepare("DELETE FROM player_sports WHERE user_id = ?");
            $d->bind_param("i", $me);
            $d->execute();
            // Only the sports the player picked. A sport just picked (before its
            // position was chosen, or with scripts off) starts at its first
            // position and the middle level, to be set after.
            $ins = $conn->prepare("INSERT INTO player_sports (user_id, sport, position, level) VALUES (?, ?, ?, ?)");
            foreach (player_picked_sports($_POST) as $sport) {
                $pos = input($_POST, 'pos_' . $sport);
                $lvl = input($_POST, 'lvl_' . $sport);
                if (!isset(PLAYER_POSITIONS[$sport][$pos])) $pos = array_key_first(PLAYER_POSITIONS[$sport]);
                if (!isset(PLAYER_LEVELS[$lvl])) $lvl = 'intermediate';
                $ins->bind_param("isss", $me, $sport, $pos, $lvl);
                $ins->execute();
            }
            $conn->commit();
        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            photo_delete($newPhoto);
            throw $e;
        }
        if (($old['photo'] ?? null) !== $photo) photo_delete($old['photo'] ?? null);   // replaced or removed
        audit('player.card_saved', ['district' => $district, 'open' => $open, 'photo' => $photo !== null]);
        flash('success', __('Your player card is saved.'));
        redirect('player.php');
    }
    photo_delete($newPhoto);
}

$card = player_card($conn, $id);
if (!$card) {
    http_response_code(404);
    render_page('Player card', view('partials/message.html', ['body' => alert_error(__('There is no player card here.'))]));
    return;
}

// ---- the card ----------------------------------------------------------
// The lead sport: its overall number, the player's position in it and six
// skill numbers, all from the people who played with them. Until enough of
// them have rated the player there, "New player" and no numbers.
$sp    = $card['main_sport'];
$sk    = $sp ? ($card['skills'][$sp] ?? ['raters' => 0, 'values' => [], 'overall' => null]) : ['raters' => 0, 'values' => [], 'overall' => null];
$pos   = $sp ? (array_column($card['sports'], 'position', 'sport')[$sp] ?? null) : null;
$private = fn(string $what) => $own && (int)$card['show_' . $what] !== 1 ? ' pc-private' : '';
$skills = '';
foreach ($sp ? PLAYER_SKILLS[$sp] : [] as $k => $label) {
    $v = $sk['values'][$k] ?? null;
    $skills .= '<div class="pc-skill"><dt>' . e(__($label)) . '</dt><dd>' . ($v !== null ? (int)$v : '–') . '</dd></div>';
}
$newNote = $sk['overall'] === null
    ? '<p class="pc-new-note">' . e($sp ? __('New player: the numbers show once :count people who played with them have rated them.', ['count' => RATING_MIN_SHOWN])
                                       : __('No sports on this card yet.')) . '</p>'
    : '';
// Other sports, each with its own overall (or "New").
$sports = '';
foreach ($card['sports'] as $s) {
    $o = $card['skills'][$s['sport']]['overall'] ?? null;
    $sports .= '<li data-sport="' . e($s['sport']) . '"><strong>' . e(__($s['sport'])) . '</strong> '
             . e(position_label($s['sport'], $s['position'])) . ' · ' . e(__(PLAYER_LEVELS[$s['level']]))
             . ' · <b>' . ($o !== null ? (int)$o : e(__('New'))) . '</b></li>';
}
$meta = [e(__(':count matches', ['count' => $card['matches']])), e(__(':points points', ['points' => $card['points']]))];
if ($card['preferred_side'] && card_visible($card, 'side', $own)) {
    $meta[] = '<span class="' . trim($private('side')) . '">' . e(__('Stronger side: :side', ['side' => __(PLAYER_SIDES[$card['preferred_side']])])) . '</span>';
}
$photo = $card['photo'] && card_visible($card, 'photo', $own)
    ? '<img class="pc-photo' . $private('photo') . '" src="player_photo.php?id=' . (int)$card['user_id'] . '&amp;v=' . e(substr($card['photo'], 0, 8))
      . '" alt="' . e(__('Photo of :name', ['name' => $card['first_name']])) . '" width="' . PHOTO_SIZE . '" height="' . PHOTO_SIZE . '">'
    : '<span class="pc-photo pc-initial" aria-hidden="true">' . e(mb_substr($card['first_name'], 0, 1)) . '</span>';

// Titles, only from Wagti's records (includes/titles.php).
$titles = '';
foreach (player_titles($conn, $id) as $tt) {
    $titles .= '<li class="pc-title" data-title="' . e($tt['key']) . '"><strong>' . e($tt['label']) . '</strong><span>' . e($tt['detail']) . '</span></li>';
}
if ($titles !== '') $titles = '<ul class="pc-titles" aria-label="' . e(__('Titles')) . '">' . $titles . '</ul>';
elseif ($own && titles_ready($conn)) $titles = '<p class="pc-titles-none">' . e(__('No title yet. Titles come only from your games on Wagti: teammates\' ratings, games played and not missed, and monthly tournaments.')) . '</p>';

$view = view('partials/player_card.html', [
    'titles'   => raw($titles),
    'overall'  => raw($sk['overall'] !== null
        ? '<span class="pc-ovr-num">' . (int)$sk['overall'] . '</span>'
        : '<span class="pc-ovr-new">' . e(__('New')) . '</span>'),
    'overall_note' => $sk['overall'] !== null
        ? __('Overall :n in :sport, from :count players who rated them', ['n' => $sk['overall'], 'sport' => __($sp), 'count' => $sk['raters']])
        : __('New player'),
    'position' => $pos ? __(PLAYER_POSITION_SHORT[$pos] ?? '') : '',
    'sport'    => $sp ? __($sp) : '',
    'sport_key'=> $sp ?? '',
    'photo'    => raw($photo),
    'name'     => $card['first_name'],
    'district' => ($card['district'] ? __($card['district']) : __('District not set')) . ' · ' . ($card['open_to_invites'] ? __('Open to invites') : __('Not taking invites')),
    'skills'   => raw($skills),
    'new_note' => raw($newNote),
    'meta'     => raw(implode(' · ', $meta)),
    'sports'   => raw($sports),
    'bio'      => raw($card['bio'] && card_visible($card, 'bio', $own) ? '<p class="pc-bio' . $private('bio') . '"><bdi>' . e($card['bio']) . '</bdi></p>' : ''),
]);

// ---- the form (your own card) -------------------------------------------
$form = '';
if ($own) {
    // The player picks their sports; only those get position and level
    // fields. The other sports' fields are there but hidden, and js/main.js
    // shows them the moment a sport is picked.
    $mine = array_column($card['sports'], null, 'sport');
    $rows = ''; $picks = '';
    foreach (SPORTS as $sport) {
        $on = isset($mine[$sport]);
        $picks .= '<label class="sport-pick"><input type="checkbox" name="sports[]" value="' . e($sport) . '" data-sport-pick="' . e($sport) . '"'
                . ($on ? ' checked' : '') . '> ' . e(__($sport)) . '</label>';
        $pos = '';
        foreach (PLAYER_POSITIONS[$sport] as $k => $label) {
            $pos .= '<option value="' . $k . '"' . (($mine[$sport]['position'] ?? '') === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
        }
        $lvl = '';
        foreach (PLAYER_LEVELS as $k => $label) {
            $lvl .= '<option value="' . $k . '"' . (($mine[$sport]['level'] ?? 'intermediate') === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
        }
        $rows .= view('partials/player_sport_row.html', ['sport' => $sport, 'sport_label' => __($sport), 'positions' => raw($pos), 'levels' => raw($lvl),
                                                         'hidden' => raw($on ? '' : ' hidden')])->html;
    }
    $districts = '<option value="">' . e(__('Choose your district')) . '</option>';
    foreach (array_keys(DISTRICTS) as $d) {
        $districts .= '<option value="' . e($d) . '"' . ($card['district'] === $d ? ' selected' : '') . '>' . e(__($d)) . '</option>';
    }
    $sides = '<option value="">' . e(__('Not set')) . '</option>';
    foreach (PLAYER_SIDES as $k => $label) {
        $sides .= '<option value="' . $k . '"' . ($card['preferred_side'] === $k ? ' selected' : '') . '>' . e(__($label)) . '</option>';
    }
    $checked = fn(string $what) => raw((int)$card['show_' . $what] === 1 ? ' checked' : '');
    $about = $details ? view('partials/player_about.html', [
        'has_photo'  => raw($card['photo'] ? '' : ' hidden'),
        'photo_hint' => __('JPEG, PNG or WebP, up to :mb MB. It is cropped square and its location data is removed.', ['mb' => round(PHOTO_MAX_BYTES / 1048576, 1)]),
        'max_bytes'  => PHOTO_MAX_BYTES,
        'sides'      => raw($sides),
        'bio'        => $card['bio'] ?? '',
        'bio_max'    => CARD_BIO_MAX,
        'show_photo' => $checked('photo'), 'show_side' => $checked('side'), 'show_bio' => $checked('bio'),
        // Folded away until used, so the page stays short; open once something is filled in or after an error.
        'open'       => raw($card['photo'] || $card['preferred_side'] || $card['bio'] || $error !== '' ? ' open' : ''),
    ])->html : '';
    $form = view('partials/player_form.html', [
        'csrf' => csrf_field(), 'rows' => raw($rows), 'picks' => raw($picks), 'districts' => raw($districts), 'about' => raw($about),
        'open_checked' => raw($card['open_to_invites'] ? ' checked' : ''),
        'ranking'      => raw(matches_ready($conn)
            ? '<label class="check-line"><input type="checkbox" name="show_in_ranking" value="1"' . ((int)$card['show_in_ranking'] === 1 ? ' checked' : '') . '> '
              . e(__('Show me in my district\'s ranking (first name and numbers only)')) . '</label>' : ''),
        'points_note' => __('Your :points points are worth :sar SAR off your own share of a group booking (up to :percent% of it).', [
            'points' => $card['points'], 'sar' => halalas_label($card['points'] * POINT_VALUE_HALALAS), 'percent' => POINTS_MAX_SHARE_PERCENT]),
    ])->html;
}

render_page($own ? 'My player card' : 'Player card', view('player.html', [
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'title'  => $own ? __('My player card') : __('Player card'),
    'card'   => $view,
    'form'   => raw($form),
    'links'  => raw(($own ? card_links($conn) : card_actions($conn, $me, $id))),
    'others' => $own ? __('Other players see your first name, district, sports, positions and levels, whether you take invites, your overall and skill numbers once :count people who played with you have rated you, your matches and your points, and the photo, foot or hand and line about you only if you tick them. Never your surname, phone or email, or who gave which score. Parts marked with a dashed line are hidden from others.', ['count' => RATING_MIN_SHOWN]) : '',
]));

// Your own card: where to go next.
function card_links(mysqli $conn): string {
    if (!matches_ready($conn)) return '';
    $l = [['open_matches.php', __('Open matches')], ['ranking.php', __('District ranking')]];
    if (social_ready($conn)) $l = array_merge($l, [['friends.php', __('Friends')], ['teams.php', __('My teams')], ['nearby.php', __('Players near you')]]);
    return '<p class="card-links">' . implode(' ', array_map(fn($x) => '<a class="btn btn-outline btn-sm" href="' . $x[0] . '">' . e($x[1]) . '</a>', $l)) . '</p>';
}

// Someone else's card: add as a friend (after playing together), block, report.
function card_actions(mysqli $conn, int $me, int $other): string {
    if (!social_ready($conn) || $me === $other) return '';
    $btn = fn(string $action, string $label, string $cls, string $confirm = '') => post_button('friends.php', ['action' => $action, 'user_id' => $other, 'back' => 'card'], $label, $cls, $confirm)->html;
    $state = friend_state($conn, $me, $other);
    $friend = match (true) {
        $state === 'friends'  => '<span class="muted">' . e(__('Friends')) . '</span>',
        $state === 'sent'     => '<span class="muted">' . e(__('Waiting for a yes')) . '</span>',
        $state === 'received' => $btn('accept', __('Accept friend request'), 'btn btn-primary btn-sm'),
        have_played_together($conn, $me, $other) => $btn('add', __('Add friend'), 'btn btn-primary btn-sm'),
        default => '<span class="muted">' . e(__('Play together to add as a friend')) . '</span>',
    };
    $reasons = '';
    foreach (REPORT_REASONS as $k => $label) $reasons .= '<option value="' . $k . '">' . e(__($label)) . '</option>';
    return '<div class="card-actions"><p class="card-links">' . $friend . ' '
         . post_button('block.php', ['user_id' => $other, 'action' => 'block'], __('Block'), 'btn btn-outline btn-sm', __('Block this player? You will not see each other in lists, invites or challenges.'))->html . '</p>'
         . view('partials/report_form.html', ['csrf' => csrf_field(), 'user_id' => $other, 'reasons' => raw($reasons)])->html . '</div>';
}

