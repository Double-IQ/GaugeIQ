<?php
declare(strict_types=1);

// Regression guard: native cloud tiles must retain Natural Colour Enhanced RGB.
// A mask-only placeholder changes daytime appearance and is not publishable.
$prefetchPath = dirname(__DIR__) . '/cron/prefetch-eumetsat-observations.php';
$apiPath = dirname(__DIR__) . '/public/api/weather-map-observation-tile.php';
$indexPath = dirname(__DIR__) . '/public/index.php';
$prefetch = file_get_contents($prefetchPath);
$api = file_get_contents($apiPath);
$index = file_get_contents($indexPath);
if (!is_string($prefetch) || !is_string($api) || !is_string($index)) {
    fwrite(STDERR, "Could not read native cloud rendering sources.\n");
    exit(1);
}
$required = [
    "if (\$naturalColourObservationTime === '') \$naturalColourObservationTime = \$cloudObservationTime;",
    'Natural Colour Enhanced RGB unavailable for cloud tile',
    "':natural-colour-enhanced-v1:rgb:' . \$naturalColourObservationTime",
    "\$satelliteMarkerValue = 'natural-colour-enhanced-v1:' . \$naturalColourObservationTime;",
    "str_contains(\$cloudTileMarkerValue, ':rgb:')",
    "'layers' => 'msg_fes:rgb_naturalenhncd'",
    "'.cloud-colour-v18'",
    "'.cloud-colour-v16'",
    "in_array((int)(\$marker['cloudStyleVersion'] ?? 0), [16, 17, 18], true)",
    "\$cloudStyleVersion = \$cloudSatelliteComplete ? 18 : 0;",
    '$cloudTileMarkerContents !== $cloudTileMarkerValue',
    'Natural Colour Enhanced imagery',
    'https://www.eumetsat.int/',
    'https://www.nasa.gov/',
];
foreach ($required as $needle) {
    if (!str_contains($prefetch . "\n" . $api . "\n" . $index, $needle)) {
        fwrite(STDERR, "Missing RGB-only cloud rendering guard: {$needle}\n");
        exit(1);
    }
}
if (str_contains($prefetch, 'mtg_fd:rgb_geocolour') ||
    str_contains($prefetch, "'natural-colour-enhanced-v1:'") ||
    str_contains($prefetch, ':mask-only-v1') ||
    str_contains($prefetch, '$red = 226.0') ||
    str_contains($prefetch, '$green = 232.0') ||
    str_contains($prefetch, '$blue = 240.0')) {
    fwrite(STDERR, "Flat-grey mask-only cloud fallback must not be published.\n");
    exit(1);
}
echo "Natural Colour Enhanced RGB cloud appearance regression passed.\n";
