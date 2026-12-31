<?php
// player_photo.php?id=N — a player's card photo, to signed-in players only,
// and to anyone but the player only if they chose to show it. The files
// themselves are never reachable from the web (uploads/.htaccess).
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/photos.php';

$id = (int)($_GET['id'] ?? 0);
$row = null;
if (isLoggedIn() && players_ready($conn) && card_details_ready($conn)) {
    $s = $conn->prepare("SELECT photo, show_photo FROM player_profiles WHERE user_id = ?");
    $s->bind_param("i", $id);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
}
$path = $row && $row['photo'] && ((int)$row['show_photo'] === 1 || $id === (int)$_SESSION['user_id']) ? photo_path($row['photo']) : null;
if (!$path || !is_file($path)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="player.jpg"');
readfile($path);
