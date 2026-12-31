<?php
// ============================================================
//  includes/photos.php — a player's own photo for their card.
//
//  Strangers see player cards, so an uploaded file is never kept or served
//  as it came in:
//    - at most PHOTO_MAX_BYTES, and a real JPEG, PNG or WebP by its content
//      (not by its name or the type the browser claims);
//    - not too small, not huge in pixels (a "decompression bomb" is a tiny
//      file that unpacks to gigabytes);
//    - turned the right way up (phones store that in EXIF), then cropped
//      square and re-encoded as a fresh JPEG of PHOTO_SIZE pixels. A fresh
//      encode carries none of the original's metadata: no EXIF, no GPS
//      location, no camera details, nothing hidden after the image data.
//  The file gets a random name in the uploads folder, which the web server
//  never serves directly (uploads/.htaccess); player_photo.php sends it only
//  to whoever may see it (the player, or everyone if they chose to show it).
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const PHOTO_TYPES      = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
const PHOTO_MIN_PIXELS = 96;          // shorter side
const PHOTO_MAX_PIXELS = 40000000;    // width × height before decoding

function photo_dir(): string {
    return rtrim(getenv('WAGTI_UPLOAD_DIR') ?: __DIR__ . '/../uploads', '/') . '/players';
}

function photo_path(string $name): ?string {
    return preg_match('/^[0-9a-f]{32}\.jpg$/', $name) ? photo_dir() . '/' . $name : null;
}

// Check and re-encode one image file. Returns ['ok' => true, 'jpeg' => bytes]
// or ['ok' => false, 'error' => a sentence for the player].
function photo_process(string $file, int $size = PHOTO_SIZE): array {
    $bad = fn(string $why) => ['ok' => false, 'error' => $why];
    clearstatcache(true, $file);
    if (!is_file($file) || filesize($file) === 0) return $bad(__('That file could not be read. Try another photo.'));
    if (filesize($file) > PHOTO_MAX_BYTES) {
        return $bad(__('That photo is too big. Choose one under :mb MB.', ['mb' => round(PHOTO_MAX_BYTES / 1048576, 1)]));
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
    $info = @getimagesize($file);
    if (!$info || !isset(PHOTO_TYPES[$info[2]]) || PHOTO_TYPES[$info[2]] !== $mime) {
        return $bad(__('That is not a photo Wagti can use. Choose a JPEG, PNG or WebP picture.'));
    }
    [$w, $h] = $info;
    if (min($w, $h) < PHOTO_MIN_PIXELS) return $bad(__('That photo is too small. Choose one at least :px pixels wide.', ['px' => PHOTO_MIN_PIXELS]));
    if ($w * $h > PHOTO_MAX_PIXELS) return $bad(__('That photo has too many pixels. Choose a smaller one.'));

    $src = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
        IMAGETYPE_PNG  => @imagecreatefrompng($file),
        IMAGETYPE_WEBP => @imagecreatefromwebp($file),
    };
    if (!$src) return $bad(__('That file could not be read. Try another photo.'));

    // Phones save photos sideways and say which way is up in EXIF. Read it,
    // turn the picture, and let the EXIF go with the rest of the metadata.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($file);
        $turn = match ((int)($exif['Orientation'] ?? 1)) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
        if ($turn) {
            $r = imagerotate($src, $turn, 0);
            if ($r) { imagedestroy($src); $src = $r; }
        }
    }
    // Centre square, scaled to $size.
    $sw = imagesx($src); $sh = imagesy($src); $side = min($sw, $sh);
    $out = imagecreatetruecolor($size, $size);
    imagefill($out, 0, 0, imagecolorallocate($out, 12, 39, 31));       // transparent PNGs get the card's green
    imagecopyresampled($out, $src, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), $size, $size, $side, $side);
    imagedestroy($src);
    ob_start();
    imagejpeg($out, null, 85);
    $jpeg = (string)ob_get_clean();
    imagedestroy($out);
    return $jpeg !== '' ? ['ok' => true, 'jpeg' => $jpeg] : $bad(__('That file could not be read. Try another photo.'));
}

// Keep re-encoded bytes under a new random name. Returns the name, or null.
function photo_store(string $jpeg): ?string {
    $dir = photo_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        error_log('Wagti: cannot create the photo folder ' . $dir);
        return null;
    }
    $name = bin2hex(random_bytes(16)) . '.jpg';
    $tmp  = $dir . '/.' . $name . '.tmp';
    if (@file_put_contents($tmp, $jpeg) === false || !@rename($tmp, $dir . '/' . $name)) {
        @unlink($tmp);
        error_log('Wagti: cannot write to the photo folder ' . $dir);
        return null;
    }
    return $name;
}

function photo_delete(?string $name): void {
    $path = $name ? photo_path($name) : null;
    if ($path && is_file($path)) @unlink($path);
}

// The upload from the card form: [name or null, error sentence or ''].
// No file chosen is not an error: [null, ''].
function photo_from_upload(?array $f): array {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, ''];
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        return [null, __('That photo is too big. Choose one under :mb MB.', ['mb' => round(PHOTO_MAX_BYTES / 1048576, 1)])];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) return [null, __('That file could not be read. Try another photo.')];
    $r = photo_process($f['tmp_name']);
    if (!$r['ok']) return [null, $r['error']];
    $name = photo_store($r['jpeg']);
    return $name ? [$name, ''] : [null, __('The photo could not be saved right now. Please try again.')];
}
