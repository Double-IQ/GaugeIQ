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
$basemapStart = strpos($source, "map.addSource('gaugeiq-satellite-basemap-2016'");
$basemapEnd = $basemapStart === false ? false : strpos($source, '});', $basemapStart);
$basemapSource = $basemapStart !== false && $basemapEnd !== false
    ? substr($source, $basemapStart, $basemapEnd - $basemapStart)
    : '';
$assert(
    str_contains($basemapSource, 'tileSize: 256') &&
    str_contains($basemapSource, 'bounds: nextBounds') &&
    preg_match('/maxzoom:\\s*13/', $basemapSource) === 1,
    'The EOx basemap must use native 256px tiles and retain its detailed zoom pyramid.'
);
$assert(
    substr_count($source, 'tileSize: 1024') === 2,
    'Both prepared EUMETSAT observation raster sources must declare their actual 1024px PNG tile size.'
);
$assert(
    str_contains($source, "const animationToggle = document.getElementById('map-animation-toggle') || { disabled: true, textContent: '', setAttribute() {}, addEventListener() {} };"),
    'The optional animation control fallback must safely support event registration.'
);
preg_match_all('/maxzoom:\\s*(\\d+)/', $source, $matches);
$maxZooms = array_map('intval', $matches[1] ?? []);
$assert($maxZooms !== [], 'Expected raster source maxzoom declarations.');
$assert(
    in_array(13, $maxZooms, true) && max($maxZooms) === 13 &&
    count(array_filter($maxZooms, static fn (int $zoom): bool => $zoom === 2)) >= 2,
    'The EOx basemap must retain native detail through z13 while the observation overlays stay capped at z2.'
);
echo "Weather-map z2 source regression tests passed.\n";
