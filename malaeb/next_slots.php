<?php
// next_slots.php — the nearest free time of each sport, as JSON, for the
// home page's bar to refresh itself (js/opening.js). The same rules as the
// booking page (next_free_slots(), includes/slots.php), worked out on every
// request and never cached.
require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(next_free_slots($conn), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
