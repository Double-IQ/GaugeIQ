<?php
declare(strict_types=1);

// Regression guard: native cloud tiles must retain MTG FCI GeoColour RGB.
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
    'MTG FCI GeoColour RGB unavailable for cloud tile',
    "':geocolour-v1:rgb:' . \$naturalColourObservationTime",
    "\$satelliteMarkerValue = 'geocolour-v1:' . \$naturalColourObservationTime;",
    "str_contains(\$cloudTileMarkerValue, ':rgb:')",
    "'layers' => 'mtg_fd:rgb_geocolour'",
    "'.cloud-colour-v17'",
    "'.cloud-colour-v16'",
    "in_array((int)(\$marker['cloudStyleVersion'] ?? 0), [16, 17], true)",
    "\$cloudStyleVersion = \$cloudSatelliteComplete ? 17 : 0;",
    '$cloudTileMarkerContents !== $cloudTileMarkerValue',
    'MTG GeoColour imagery',
    'https://www.eumetsat.int/',
    'https://www.nasa.gov/',
];
foreach ($required as $needle) {
    if (!str_contains($prefetch . "\n" . $api . "\n" . $index, $needle)) {
        fwrite(STDERR, "Missing RGB-only cloud rendering guard: {$needle}\n");
        exit(1);
    }
}
if (str_contains($prefetch, 'msg_fes:rgb_naturalenhncd') ||
    str_contains($prefetch, "'rgb-v1:'") ||
    str_contains($prefetch, ':mask-only-v1') ||
    str_contains($prefetch, '$red = 226.0') ||
    str_contains($prefetch, '$green = 232.0') ||
    str_contains($prefetch, '$blue = 240.0')) {
    fwrite(STDERR, "Flat-grey mask-only cloud fallback must not be published.\n");
    exit(1);
}
echo "MTG FCI GeoColour RGB cloud appearance regression passed.\n";
