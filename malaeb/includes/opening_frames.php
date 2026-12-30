<?php
// ============================================================
//  opening_frames.php — the pictures for the opening, if they are there.
//
//  The opening can play pre-rendered pictures instead of drawing in 3D
//  (js/opening/frames.js). They live in
//      img/opening/frames/<sport>/phone/000.webp, 001.webp ...   portrait
//      img/opening/frames/<sport>/wide/000.webp ...              computer
//      img/opening/frames/<sport>/turn/000.webp ...              court viewer
//  with <sport> in lower case (football, padel ...). A sport counts once it
//  has both a phone and a wide set; numbering must start at 000 with no gaps.
//
//  The result goes on the page as data-frames. Its "v" is a hash of every
//  file's name, size and time, added to each picture's address, so the
//  pictures are cached for a year (img/opening/frames/.htaccess) and still
//  change the moment new ones are copied in. No pictures: [] and the opening
//  stays the live 3D one.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const OPENING_FRAME_FORMS = ['phone', 'wide', 'turn'];

function opening_frames(?string $dir = null): array {
    $dir ??= dirname(__DIR__) . '/img/opening/frames';
    $sports = [];
    $sig = '';
    foreach (SPORTS as $sport) {
        $forms = [];
        foreach (OPENING_FRAME_FORMS as $form) {
            $n = 0;
            while (is_file($f = sprintf('%s/%s/%s/%03d.webp', $dir, strtolower($sport), $form, $n))) {
                $sig .= "$f " . filesize($f) . ' ' . filemtime($f) . "\n";
                $n++;
            }
            if ($n > 0) $forms[$form] = $n;
        }
        if (isset($forms['phone'], $forms['wide'])) $sports[$sport] = $forms;
    }
    return $sports ? ['v' => substr(sha1($sig), 0, 12), 'sports' => $sports] : [];
}
