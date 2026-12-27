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
    str_contains($basemapSource, 'SERVICE=WMS') &&
    str_contains($basemapSource, 'LAYERS=s2cloudless_3857') &&
    str_contains($basemapSource, 'WIDTH=512&HEIGHT=512') &&
    str_contains($basemapSource, 'BBOX={bbox-epsg-3857}') &&
    str_contains($basemapSource, 'tileSize: 512') &&
    str_contains($basemapSource, 'bounds: nextBounds') &&
    preg_match('/maxzoom:\\s*13/', $basemapSource) === 1,
    'The EOx 2016 WMS basemap must request 512px images using each tile BBOX while retaining the exact selected region and detail zoom pyramid.'
);
$assert(
    substr_count($source, 'tileSize: 512') >= 2,
    'Both prepared EUMETSAT observation raster sources must retain 512px logical tiles.'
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
$assert(
    str_contains($source, "localStorage.setItem('gaugeiqWeatherMapZoom', '2')") &&
    str_contains($source, "localStorage.setItem('gaugeiqWeatherMapZoomFixVersion', '2')"),
    'Previously saved zoom-4 preferences must be migrated to zoom 2.'
);
$assert(
    str_contains($source, 'map.setMaxZoom(2)') &&
    str_contains($source, 'map.jumpTo({ zoom: 2 })'),
    'The post-load coverage handler must also keep the map fixed at zoom 2.'
);
$assert(
    !str_contains($source, 'map.setMaxZoom(4)') &&
    !str_contains($source, "localStorage.setItem('gaugeiqWeatherMapZoom', '4')"),
    'No later handler or migration may restore zoom 4.'
);
echo "Weather-map z2 source regression tests passed.\n";
