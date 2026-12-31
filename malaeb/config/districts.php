<?php
// ============================================================
//  config/districts.php — Riyadh districts, for "nearby".
//
//  A player picks their district on their card; a court's district is the
//  start of its location ("Al Nakheel District, Riyadh"). "Nearby" is the
//  straight-line distance between the two districts' centres, against
//  NEARBY_KM (config/features.php).
//
//  The centres are approximate (to about a kilometre) and should be checked
//  before launch; adding a district is one line here plus its Arabic name in
//  includes/lang/ar.php.
// ============================================================

defined('MALAEB') or exit('Direct access is not allowed.');

const DISTRICTS = [
    'Al Olaya'           => [24.6950, 46.6850],
    'Al Sulimaniyah'     => [24.7020, 46.7010],
    'Al Malaz'           => [24.6620, 46.7290],
    'Diplomatic Quarter' => [24.6830, 46.6230],
    'Al Wurud'           => [24.7200, 46.6780],
    'Al Muruj'           => [24.7520, 46.6650],
    'Al Nakheel'         => [24.7480, 46.6350],
    'Al Ghadir'          => [24.7730, 46.6600],
    'Al Aqiq'            => [24.7720, 46.6290],
    'Hittin'             => [24.7600, 46.5960],
    'Al Nuzha'           => [24.7560, 46.7130],
    'Al Rabi'            => [24.7910, 46.6600],
    'Al Sahafa'          => [24.8020, 46.6400],
    'Al Malqa'           => [24.8090, 46.6100],
    'Al Yasmin'          => [24.8300, 46.6400],
    'Al Narjis'          => [24.8600, 46.6600],
    'Qurtubah'           => [24.8100, 46.7400],
    'Al Rawdah'          => [24.7400, 46.7700],
];
