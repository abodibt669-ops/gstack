<?php
// owner/edit_court.php — edit a court you own.
// ownedCourt() is the whole access control: it returns null both when the court
// doesn't exist and when it belongs to someone else, so the response is
// identical either way and can't be used to discover which ids exist.
require_once __DIR__ . '/../bootstrap.php';
requireOwner('../');

$courtId = (int)($_GET['id'] ?? $_POST['court_id'] ?? 0);
$court   = ownedCourt($conn, $courtId);

if (!$court) {
    flash('error', __('Court not found.'));
    redirect('dashboard.php');
}

$error = '';
$name  = $court['name'];
$sport = $court['sport_type'];
$loc   = $court['location'];
$price = $court['price_per_hour'];
$stat  = $court['status'];

if (isPost()) {
    csrf_check();
    $name  = input($_POST, 'name');
    $sport = input($_POST, 'sport_type');
    $loc   = input($_POST, 'location');
    $price = input($_POST, 'price_per_hour');
    $stat  = input($_POST, 'status');

    if ($name === '' || mb_strlen($name) > 100) {
        $error = __("Court name is required (up to 100 characters).");
    } elseif (!valid_choice($sport, SPORTS)) {
        $error = __("Please choose a sport from the list.");
    } elseif ($loc === '' || mb_strlen($loc) > 150) {
        $error = __("Location is required (up to 150 characters).");
    } elseif (!is_numeric($price) || (float)$price <= 0 || (float)$price > 999999) {
        $error = __("Price must be a number greater than zero.");
    } elseif (!valid_choice($stat, COURT_STATUSES)) {
        $error = __("Please choose a valid status.");
    } else {
        $priceValue = round((float)$price, 2);
        // The WHERE re-checks ownership, so even a race between the load above
        // and this update can't write to a court the user no longer owns.
        $sql = "UPDATE courts SET name=?, sport_type=?, location=?, price_per_hour=?, status=?
                WHERE court_id=?" . (isAdmin() ? '' : ' AND owner_id=?');
        $stmt = $conn->prepare($sql);
        if (isAdmin()) {
            $stmt->bind_param("sssdsi", $name, $sport, $loc, $priceValue, $stat, $courtId);
        } else {
            $ownerId = (int)$_SESSION['user_id'];
            $stmt->bind_param("sssdsii", $name, $sport, $loc, $priceValue, $stat, $courtId, $ownerId);
        }
        $stmt->execute();
        audit('owner.court_updated', ['court' => $courtId, 'price' => $priceValue, 'status' => $stat]);
        amenities_save($conn, $courtId, amenities_from_post($_POST));

        flash('success', __("Court updated."));
        redirect('dashboard.php');
    }
}

$sportOptions = '';
foreach (SPORTS as $s) {
    $sportOptions .= '<option value="' . e($s) . '"' . ($sport === $s ? ' selected' : '') . '>' . e(__($s)) . '</option>';
}
$statusOptions = '';
foreach (COURT_STATUSES as $val => $label) {
    $statusOptions .= '<option value="' . e($val) . '"' . ($stat === $val ? ' selected' : '') . '>' . e(__($label)) . '</option>';
}

$content = view('owner/court_form.html', [
    'heading'        => __('Edit court'),
    'submit_label'   => __('Save changes'),
    'action'         => 'edit_court.php',
    'court_id'       => (int)$court['court_id'],
    'alerts'         => $error ? alert_error($error) : '',
    'name'           => $name,
    'location'       => $loc,
    'price'          => $price,
    'sport_options'  => raw($sportOptions),
    'status_options' => raw($statusOptions),
    'amenities'      => raw(amenities_field_html($conn, isPost() ? amenities_from_post($_POST) : amenities_of($conn, (int)$court['court_id']))),
    'csrf'           => csrf_field(),
]);

render_page('Edit court', $content, '../');
