<?php
declare(strict_types=1);

// Regression guard: the cloud overlay requires the actual MSG WMS cloud mask
// and the matching Natural Colour Enhanced RGB tile. Neither may be substituted
// with a native FCI mask, a flat-grey fallback, or an RGB-only image.
$prefetchPath = dirname(__DIR__) . '/cron/prefetch-eumetsat-observations.php';
$apiPath = dirname(__DIR__) . '/public/api/weather-map-observation-tile.php';
$framesPath = dirname(__DIR__) . '/public/api/weather-map-frames.php';
$prefetch = file_get_contents($prefetchPath);
$api = file_get_contents($apiPath);
$frames = file_get_contents($framesPath);
if (!is_string($prefetch) || !is_string($api) || !is_string($frames)) {
    fwrite(STDERR, "Could not read WMS cloud rendering sources.\n");
    exit(1);
}
$required = [
    "'msg_fes:clm'",
    "'msg_fes:rgb_naturalenhncd'",
    "'layers' => 'msg_fes:rgb_naturalenhncd'",
    "'cloudSource' => 'EUMETSAT WMS cloud mask'",
    "'cloudStyleVersion' => \$cloudStyleVersion",
    "\$cloudStyleVersion = \$cloudSatelliteComplete ? 19 : 0;",
    "'.cloud-colour-v19'",
    "'wms-clm-v1:'",
    "'natural-colour-enhanced-v1:rgb:'",
    "str_contains(\$cloudTileMarkerValue, ':rgb:')",
    'Natural Colour Enhanced RGB unavailable for cloud tile',
    'Natural Colour Enhanced satellite imagery',
    "https://www.eumetsat.int/",
];
foreach ($required as $needle) {
    if (!str_contains($prefetch . "\n" . $api . "\n" . $frames, $needle)) {
        fwrite(STDERR, "Missing WMS cloud rendering guard: {$needle}\n");
        exit(1);
    }
}
if (str_contains($prefetch, 'decode_fci_cloud') ||
    str_contains($prefetch, 'nativeCloudMaskPathsByFrame') ||
    str_contains($prefetch, 'mtg_fd:rgb_geocolour') ||
    str_contains($prefetch, ':mask-only-v1')) {
    fwrite(STDERR, "Native FCI or mask-only cloud processing must not be used by the restored WMS pipeline.\n");
    exit(1);
}
echo "MSG WMS cloud-mask and Natural Colour Enhanced RGB regression passed.\n";
