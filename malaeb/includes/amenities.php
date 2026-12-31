<?php
// ============================================================
//  includes/amenities.php — is the court covered, is it air-conditioned?
//
//  Two boxes on every court form (owner and admin), shown on the court
//  cards and the booking page, and a filter on the courts list. In summer an
//  air-conditioned or covered court is what many players look for first.
//  Off until migrations/025_court_amenities.sql.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

function amenities_ready(mysqli $conn): bool {
    return schema_ready($conn, '025_court_amenities.sql', ['courts.is_covered', 'courts.has_ac']);
}

function amenities_from_post(array $post): array {
    return ['covered' => !empty($post['is_covered']) ? 1 : 0, 'ac' => !empty($post['has_ac']) ? 1 : 0];
}

// [covered, ac] as stored, for a form.
function amenities_of(mysqli $conn, int $courtId): array {
    if (!amenities_ready($conn) || !$courtId) return ['covered' => 0, 'ac' => 0];
    $q = $conn->prepare("SELECT is_covered, has_ac FROM courts WHERE court_id = ?");
    $q->bind_param("i", $courtId);
    $q->execute();
    $r = $q->get_result()->fetch_assoc();
    return ['covered' => (int)($r['is_covered'] ?? 0), 'ac' => (int)($r['has_ac'] ?? 0)];
}

function amenities_save(mysqli $conn, int $courtId, array $f): void {
    if (!amenities_ready($conn) || !$courtId) return;
    $q = $conn->prepare("UPDATE courts SET is_covered = ?, has_ac = ? WHERE court_id = ?");
    $q->bind_param("iii", $f['covered'], $f['ac'], $courtId);
    $q->execute();
}

// The two boxes for a court form. '' before the migration.
function amenities_field_html(mysqli $conn, array $f): string {
    if (!amenities_ready($conn)) return '';
    return '<fieldset class="choice-row"><legend>' . e(__('The court')) . '</legend>'
         . '<label class="check-line"><input type="checkbox" name="is_covered" value="1"' . ($f['covered'] ? ' checked' : '') . '> ' . e(__('Covered (roof or shade)')) . '</label>'
         . '<label class="check-line"><input type="checkbox" name="has_ac" value="1"' . ($f['ac'] ? ' checked' : '') . '> ' . e(__('Air-conditioned')) . '</label></fieldset>';
}

// "Covered · Air-conditioned" (or "Open air") as small badges. $c is a courts
// row with is_covered / has_ac (missing before the migration: nothing shown).
function amenities_badges_html(array $c): string {
    if (!array_key_exists('is_covered', $c)) return '';
    $out = '';
    if ((int)$c['has_ac']) $out .= '<span class="amenity amenity-ac">' . e(__('Air-conditioned')) . '</span>';
    if ((int)$c['is_covered']) $out .= '<span class="amenity amenity-covered">' . e(__('Covered')) . '</span>';
    if ($out === '') $out = '<span class="amenity amenity-open">' . e(__('Open air')) . '</span>';
    return '<p class="amenities">' . $out . '</p>';
}

// The columns to select with a court, so the badges can show.
function amenities_cols(mysqli $conn, string $alias = ''): string {
    $p = $alias === '' ? '' : $alias . '.';
    return amenities_ready($conn) ? "{$p}is_covered, {$p}has_ac" : '0 AS is_covered_off';
}
