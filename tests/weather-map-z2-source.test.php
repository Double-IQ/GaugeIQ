<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
if (!is_string($source)) {
    throw new RuntimeException('Could not read weather-map.js.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$assert(
    preg_match('/const probeZoom = 2;/', $source) === 1,
    'Weather-map tile health probes must use zoom 2.'
);
$assert(
    preg_match('/minZoom:\\s*2,\\s*maxZoom:\\s*2/', $source) === 1,
    'The MapLibre view must remain locked to zoom 2.'
);
$assert(
    substr_count($source, 'tileSize: 512') >= 2,
    'Both prepared EUMETSAT raster sources must use 512px tiles; additional 512px sources such as the basemap are permitted.'
);
$assert(
    str_contains($source, "const animationToggle = document.getElementById('map-animation-toggle') || { disabled: true, textContent: '', setAttribute() {}, addEventListener() {} };"),
    'The optional animation control fallback must safely support event registration.'
);
preg_match_all('/maxzoom:\\s*(\\d+)/', $source, $matches);
$maxZooms = array_map('intval', $matches[1] ?? []);
$assert($maxZooms !== [], 'Expected raster source maxzoom declarations.');
$assert(max($maxZooms) === 2, 'Every weather raster source must be capped at zoom 2.');
echo "Weather-map z2 source regression tests passed.\\n";
