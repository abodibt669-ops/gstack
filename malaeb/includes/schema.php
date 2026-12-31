<?php
// ============================================================
//  includes/schema.php — has a feature's migration run?
//
//  Each feature added after the first release brings its own migration
//  (migrations/006_... and on). Until it has run, the feature stays off,
//  the rest of the site works as before, and the log says what to run.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

// True once every table (and "table.column") in $needs exists. Asked once per
// request per feature.
function schema_ready(mysqli $conn, string $migration, array $needs): bool {
    static $known = [];
    if (isset($known[$migration])) return $known[$migration];
    $missing = 0;
    foreach ($needs as $need) {
        [$table, $column] = array_pad(explode('.', $need, 2), 2, null);
        $stmt = $column === null
            ? $conn->prepare("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?")
            : $conn->prepare("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $column === null ? $stmt->bind_param("s", $table) : $stmt->bind_param("ss", $table, $column);
        $stmt->execute();
        if ((int)$stmt->get_result()->fetch_assoc()['n'] === 0) $missing++;
    }
    if ($missing) error_log("Wagti: a feature is OFF until migrations/{$migration} has run.");
    return $known[$migration] = $missing === 0;
}
