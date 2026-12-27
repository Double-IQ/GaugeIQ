<?php
declare(strict_types=1);

// Regression guard: the cloud prefetcher writes this explicit suffix when
// Natural Colour RGB is absent, including when an RGB timestamp was selected
// but the optional RGB tile request failed. The read-only tile API must accept
// the same provenance or every valid native cloud tile is rejected with 503.
$apiPath = dirname(__DIR__) . '/public/api/weather-map-observation-tile.php';
$api = file_get_contents($apiPath);
if (!is_string($api)) {
    fwrite(STDERR, "Could not read weather-map observation tile API.\n");
    exit(1);
}
$required = [
    "':mask-only-v1'",
    "in_array(\$cloudTileMarkerContents, \$cloudTileMarkerValues, true)",
    "preg_replace('/:rgb:.+$/', ':mask-only-v1', \$cloudTileMarkerValue)",
];
foreach ($required as $needle) {
    if (!str_contains($api, $needle)) {
        fwrite(STDERR, "Missing mask-only cloud tile provenance handling: {$needle}\n");
        exit(1);
    }
}
echo "Native mask-only cloud tile provenance regression passed.\n";
