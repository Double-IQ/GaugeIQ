<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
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
    str_contains($cloudRgbSource, "'width' => (string)$requestSize") &&
    str_contains($cloudRgbSource, "'height' => (string)$requestSize"),
    'Natural Colour Enhanced RGB must be requested at native 1024px resolution.'
);
$assert(
    str_contains($source, "'msg_fes:clm'") &&
    str_contains($source, "'msg_fes:rgb_naturalenhncd'") &&
    str_contains($source, '$expectedTilePixels = 1024;') &&
    str_contains($source, '$expectedVerifyPixels = 1024;'),
    'Cloud-mask, Natural Colour RGB and rainfall tiles must retain their existing 1024px source resolution.'
);
$assert(
    str_contains($source, 'EumetsatRainfallTileRenderer::recolourPng($rawPng)') &&
    str_contains($source, "'layers' => \$layer") &&
    str_contains($source, "'time' => \$variable === 'precipitation' ? \$rainObservationTime : \$time") &&
    !str_contains($source, 'H60BNativeGrid'),
    'Rainfall must remain independently matched EUMETSAT WMS imagery, not H60B NetCDF.'
);
$assert(
    str_contains($source, "$" . "cloudColourMarker = $" . "path . '.cloud-colour-v19';") &&
    str_contains($source, "$" . "cloudColourMarkerValue = 'wms-clm-v1:'") &&
    str_contains($source, "$" . "cloudStyleVersion = $" . "cloudSatelliteComplete ? 19 : 0;"),
    'WMS cloud provenance v19 must invalidate previous FCI-generated cloud output tiles.'
);
$assert(
    str_contains($source, "$" . "rawSourceMarker = $" . "rawPath . '.time';") &&
    str_contains($source, "'wms-clm-v1:' . $" . "cloudObservationTime"),
    'Raw source cache must reject masks left by the retired native FCI pipeline.'
);
$assert(
    str_contains($source, '$retryableResponse = in_array($status, $retryableStatuses, true) || ($status === 200 && !$valid);'),
    'Transient HTTP 200 responses containing an invalid PNG must be retried.'
);
$assert(
    str_contains($source, 'clearstatcache(true, $verifyPath);') &&
    str_contains($source, '$actualDimensions'),
    'Tile publication verification must refresh filesystem metadata and report exact missing-tile diagnostics.'
);
echo "Weather-map WMS cloud resolution tests passed.\n";
