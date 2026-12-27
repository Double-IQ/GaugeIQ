<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$cloudRgbStart = strpos($source, '$fetchCloudSatellitePng = static function');
$cloudRgbEnd = strpos($source, '$activeFrameTimesByRegion', $cloudRgbStart === false ? 0 : $cloudRgbStart);
$cloudRgbSource = $cloudRgbStart !== false && $cloudRgbEnd !== false
    ? substr($source, $cloudRgbStart, $cloudRgbEnd - $cloudRgbStart)
    : '';
$assert(
    $cloudRgbSource !== '' &&
    str_contains($cloudRgbSource, '$requestSize = 1024;') &&
    str_contains($cloudRgbSource, '\'width\' => (string)$requestSize') &&
    str_contains($cloudRgbSource, '\'height\' => (string)$requestSize'),
    'Natural Colour Enhanced RGB must be requested at native 1024px resolution, not upscaled from 512px.'
);
$assert(
    str_contains($source, '$requestSize = 1024;') &&
    str_contains($source, '$expectedTilePixels = 1024;') &&
    str_contains($source, '$expectedVerifyPixels = 1024;'),
    'Cloud and restored satellite-image rainfall tiles must retain their 1024px source resolution.'
);
$assert(
    str_contains($source, 'EumetsatRainfallTileRenderer::recolourPng($rawPng)') &&
    str_contains($source, "'layers' => \$layer") &&
    str_contains($source, '\'time\' => $variable === \'precipitation\' ? $rainObservationTime : $time') &&
    !str_contains($source, 'H60BNativeGrid'),
    'Rainfall must use independently matched EUMETSAT WMS imagery, not the retired H60B NetCDF decoder.'
);
$assert(
    str_contains($source, ".cloud-colour-v18"),
    'The cloud processing marker must invalidate previously cached 1024px cloud output tiles.'
);
$assert(
    str_contains($source, '$expectedVerifyPixels = 1024;'),
    'Publication verification must validate both cloud and rainfall imagery at 1024px.'
);
$assert(
    str_contains($source, "\$cloudColourMarker = \$path . '.cloud-colour-v18';") &&
    str_contains($source, "\$cloudColourMarkerValue = 'fci-netcdf-v1:'") &&
    str_contains($source, "\$satelliteMarkerValue = 'natural-colour-enhanced-v1:' . \$naturalColourObservationTime;") &&
    str_contains($source, '$cloudStyleVersion = $cloudSatelliteComplete ? 18 : 0;') &&
    str_contains($source, "'cloudStyleVersion' => \$cloudStyleVersion"),
    'The native FCI cloud marker must invalidate stale tiles and publish style version 17.'
);
$assert(
    str_contains($source, '$retryableResponse = in_array($status, $retryableStatuses, true) || ($status === 200 && !$valid);'),
    'Transient HTTP 200 responses containing an invalid PNG must be retried rather than aborting the entire observed frame set.'
);
$assert(
    str_contains($source, 'clearstatcache(true, $verifyPath);') &&
    str_contains($source, '$actualDimensions'),
    'Tile publication verification must refresh filesystem metadata and report exact missing-tile diagnostics.'
);
echo "Weather-map cloud resolution tests passed.\n";
