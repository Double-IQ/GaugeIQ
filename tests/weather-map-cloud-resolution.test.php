<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$assert(
    str_contains($source, '$requestSize = 512;'),
    'Natural Colour Enhanced cloud imagery must be requested at 512px to avoid the observed 1024px WMS timeout.'
);
$assert(
    str_contains($source, 'imagecopyresampled($resampled, $satellite') &&
    str_contains($source, '$requestSize = 512;'),
    'The 512px Natural Colour image must be resampled to align with the 1024px cloud mask.'
);
$assert(
    str_contains($source, '$expectedTilePixels = $variable === \'cloud_cover\' ? 1024 : 512;'),
    'Cloud mask tiles must use 1024px while native H60B precipitation remains at 512px.'
);
$assert(
    str_contains($source, ".cloud-colour-v14"),
    'The cloud processing marker must invalidate previously cached 1024px cloud output tiles.'
);
$assert(
    str_contains($source, '$expectedVerifyPixels = $verifyVariable === \'cloud_cover\' ? 1024 : 512;'),
    'Publication verification must validate cloud tiles at 1024px and H60B precipitation tiles at 512px.'
);
$assert(
    str_contains($source, ".cloud-colour-v14', 'v14'") &&
    str_contains($source, '$cloudStyleVersion = $cloudSatelliteComplete ? 14 : 0;'),
    'The stored cloud marker and published cloud style version must both be v14.'
);
$assert(
    str_contains($source, '$retryableResponse = in_array($status, $retryableStatuses, true) || ($status === 200 && !$valid);'),
    'Transient HTTP 200 responses containing an invalid PNG must be retried rather than aborting the entire observed frame set.'
);
$assert(
    str_contains($source, 'clearstatcache(true, $verifyPath);') &&
    str_contains($source, "'dimensions=' . $actualDimensions"),
    'Tile publication verification must refresh filesystem metadata and report exact missing-tile diagnostics.'
);
echo "Weather-map cloud resolution tests passed.\n";
