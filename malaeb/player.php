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

    // The fuller card: photo, birth date, strong side, a line about yourself,
    // and which of them other players see.
    $old = player_card($conn, $me);
    $photo = $old['photo'] ?? null; $newPhoto = null;
    $birth = null; $side = null; $bio = null;
    if ($details) {
        [$newPhoto, $error] = photo_from_upload($_FILES['photo'] ?? null);
        if ($newPhoto) $photo = $newPhoto;
        elseif (!empty($_POST['remove_photo'])) $photo = null;
        if ($error === '') [$birth, $error] = card_birth_date(input($_POST, 'birth_date'), new DateTimeImmutable('today'));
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
            if ($details) {
                $show = array_map(fn($k) => !empty($_POST['show_' . $k]) ? 1 : 0, ['photo' => 'photo', 'age' => 'age', 'side' => 'side', 'bio' => 'bio']);
                $u = $conn->prepare("UPDATE player_profiles SET photo = ?, birth_date = ?, preferred_side = ?, bio = ?,
                                            show_photo = ?, show_age = ?, show_side = ?, show_bio = ? WHERE user_id = ?");
                $u->bind_param("ssssiiiii", $photo, $birth, $side, $bio, $show['photo'], $show['age'], $show['side'], $show['bio'], $me);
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
$main = $card['sports'][0] ?? null;          // the first sport picked leads the card
$sports = '';
foreach ($card['sports'] as $s) {
    $sports .= '<li data-sport="' . e($s['sport']) . '"><strong>' . e(__($s['sport'])) . '</strong> '
             . e(position_label($s['sport'], $s['position'])) . ' · ' . e(__(PLAYER_LEVELS[$s['level']])) . '</li>';
}
// Small numbers under the name: always matches, rating and points; age and
// strong side only where the player shows them (or it is their own card).
$private = fn(string $what) => $own && (int)$card['show_' . $what] !== 1 ? ' pc-private' : '';
$stat = fn(string $value, string $label, string $cls = '') => '<div class="pc-stat' . $cls . '"><dt>' . e($label) . '</dt><dd>' . $value . '</dd></div>';
$stats = $stat(e((string)$card['matches']), __('Matches'))
       . $stat($card['rating'] !== null ? e(number_format($card['rating'], 1)) : '–', __('Rating'))
       . $stat(e((string)$card['points']), __('Points'));
if ($card['age'] !== null && card_visible($card, 'age', $own)) $stats .= $stat(e((string)$card['age']), __('Age'), $private('age'));
if ($card['preferred_side'] && card_visible($card, 'side', $own)) $stats .= $stat(e(__(PLAYER_SIDES[$card['preferred_side']])), __('Foot / hand'), $private('side'));
$stats .= $stat(e((string)$card['raters']), __('Ratings'));

$photo = $card['photo'] && card_visible($card, 'photo', $own)
    ? '<img class="pc-photo' . $private('photo') . '" src="player_photo.php?id=' . (int)$card['user_id'] . '&amp;v=' . e(substr($card['photo'], 0, 8))
      . '" alt="' . e(__('Photo of :name', ['name' => $card['first_name']])) . '" width="' . PHOTO_SIZE . '" height="' . PHOTO_SIZE . '">'
    : '<span class="pc-photo pc-initial" aria-hidden="true">' . e(mb_substr($card['first_name'], 0, 1)) . '</span>';

$view = view('partials/player_card.html', [
    'overall'  => raw($card['overall'] !== null
        ? '<span class="pc-ovr-num">' . (int)$card['overall'] . '</span>'
        : '<span class="pc-ovr-new">' . e(__('New')) . '</span>'),
    'overall_note' => $card['overall'] !== null
        ? __('Overall :n, from :count ratings and :matches matches', ['n' => $card['overall'], 'count' => $card['raters'], 'matches' => $card['matches']])
        : __('New player: the number shows once :count people have rated them', ['count' => RATING_MIN_SHOWN]),
    'position' => $main ? __(PLAYER_POSITION_SHORT[$main['position']] ?? '') : '',
    'sport'    => $main ? __($main['sport']) : '',
    'sport_key'=> $main['sport'] ?? '',
    'photo'    => raw($photo),
    'name'     => $card['first_name'],
    'district' => $card['district'] ? __($card['district']) : __('District not set'),
    'open'     => $card['open_to_invites'] ? __('Open to invites') : __('Not taking invites'),
    'stats'    => raw($stats),
    'sports'   => raw($sports ?: '<li class="pc-none">' . e(__('No sports on this card yet.')) . '</li>'),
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
        'birth_date' => $card['birth_date'] ?? '',
        'birth_max'  => (new DateTimeImmutable('today'))->modify('-' . CARD_AGE_MIN . ' years')->format('Y-m-d'),
        'birth_min'  => (new DateTimeImmutable('today'))->modify('-' . CARD_AGE_MAX . ' years')->format('Y-m-d'),
        'sides'      => raw($sides),
        'bio'        => $card['bio'] ?? '',
        'bio_max'    => CARD_BIO_MAX,
        'show_photo' => $checked('photo'), 'show_age' => $checked('age'), 'show_side' => $checked('side'), 'show_bio' => $checked('bio'),
        // Folded away until used, so the page stays short; open once something is filled in or after an error.
        'open'       => raw($card['photo'] || $card['birth_date'] || $card['preferred_side'] || $card['bio'] || $error !== '' ? ' open' : ''),
    ])->html : '';
    $form = view('partials/player_form.html', [
        'csrf' => csrf_field(), 'rows' => raw($rows), 'picks' => raw($picks), 'districts' => raw($districts), 'about' => raw($about),
        'open_checked' => raw($card['open_to_invites'] ? ' checked' : ''),
        'points_note' => __('Your :points points are worth :sar SAR off your own share of a group booking (up to :percent% of it).', [
            'points' => $card['points'], 'sar' => halalas_label($card['points'] * POINT_VALUE_HALALAS), 'percent' => POINTS_MAX_SHARE_PERCENT]),
    ])->html;
}

render_page($own ? 'My player card' : 'Player card', view('player.html', [
    'alerts' => raw(take_flash()->html . ($error ? alert_error($error)->html : '')),
    'title'  => $own ? __('My player card') : __('Player card'),
    'card'   => $view,
    'form'   => raw($form),
    'others' => $own ? __('Other players see your first name, district, sports, positions and levels, whether you take invites, your rating once :count people have rated you, your matches and your points, and the photo, age, foot or hand and line about you only if you tick them. Never your surname, birth date, phone or email. Parts marked with a dashed line are hidden from others.', ['count' => RATING_MIN_SHOWN]) : '',
]));
