<?php
// ============================================================
//  opening_frames.php — the pictures for the opening, if they are there.
//
//  The opening is a filmed-looking camera move (js/opening/scene.js): the
//  ball goes in, the clock of twelve courts comes up at once at the hour of
//  the nearest free time, then the camera comes down on your lit court. Each sport
//  has its own pictures, one file each, in img/opening/film/:
//      <Sport>/p/000.webp ... 111.webp   the film, tall screens
//      <Sport>/w/000.webp ... 111.webp   the film, wide screens
//      <Sport>/t/000.webp ... 047.webp   the court from all round (viewer)
//      <Sport>/c/...                     the clock of twelve courts
//      front-<Sport>-p.webp, front-<Sport>-w.webp, ball-<Sport>.jpg, card-<Sport>.jpg
//  A sport counts only when every one of its pictures is there, because the
//  scene's timing is written for exactly these (old code with new pictures,
//  or the reverse, does not play right).
//
//  The result goes on the page as data-frames. Its "v" is a hash of every
//  file's name, size and time, added to each picture's address, so the
//  pictures are cached for a year (img/opening/film/.htaccess) and still
//  change the moment new ones are copied in. No complete sport: [] and the
//  opening shows its still pictures.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const OPENING_FILM = ['p' => 112, 'w' => 112, 't' => 48];
// The clock: its two shapes, the ball, the lit court, the ring and one
// picture for each hour, so it can stand at the hour of the real next free time.
const OPENING_CLOCK = ['p', 'w', 'ball', 'mine', 'ring', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'h7', 'h8', 'h9', 'h10', 'h11', 'h12'];

function opening_frames(?string $dir = null): array {
    $dir ??= dirname(__DIR__) . '/img/opening/film';
    $sports = [];
    $sig = '';
    foreach (SPORTS as $sport) {
        $files = ["front-$sport-p.webp", "front-$sport-w.webp", "ball-$sport.jpg", "card-$sport.jpg"];
        foreach (OPENING_FILM as $kind => $n) {
            for ($i = 0; $i < $n; $i++) $files[] = sprintf('%s/%s/%03d.webp', $sport, $kind, $i);
        }
        foreach (OPENING_CLOCK as $c) $files[] = "$sport/c/$c.webp";
        $one = '';
        foreach ($files as $f) {
            $path = "$dir/$f";
            if (!is_file($path)) continue 2;          // a picture is missing: not this sport
            $one .= "$f " . filesize($path) . ' ' . filemtime($path) . "\n";
        }
        $sig .= $one;
        $sports[$sport] = OPENING_FILM;
    }
    return $sports ? ['v' => substr(sha1($sig), 0, 12), 'sports' => $sports] : [];
}
