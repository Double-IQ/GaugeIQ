<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frames = file_get_contents($root . '/public/api/weather-map-frames.php');
$health = file_get_contents($root . '/public/js/admin-eumetsat-health.js');
$admin = file_get_contents($root . '/public/admin.php');
$prefetch = file_get_contents($root . '/cron/prefetch-eumetsat-observations.php');
$lightningWorker = file_get_contents($root . '/cron/refresh-lightning-native-local.sh');
$tileApi = file_get_contents($root . '/public/api/weather-map-observation-tile.php');
$adminApi = file_get_contents($root . '/public/api/admin-eumetsat-prefetch.php');
$mapJs = file_get_contents($root . '/public/js/weather-map.js');

foreach ([$frames, $health, $admin, $prefetch, $lightningWorker, $tileApi, $adminApi, $mapJs] as $source) {
    if (!is_string($source)) throw new RuntimeException('Could not read independent satellite feed sources.');
}

if (!str_contains($lightningWorker, '"last_success_at"') ||
    !str_contains($lightningWorker, '"source_coverage_end"') ||
    !str_contains($lightningWorker, '"detection_count"') ||
    !str_contains($health, 'worker?.last_success_at') ||
    !str_contains($health, 'worker?.source_coverage_end')) {
    throw new RuntimeException('Native lightning worker health must retain successful-refresh and source-coverage timestamps.');
}

if (str_contains($prefetch, 'refresh-cloud-native-local.sh') ||
    !str_contains($prefetch, 'refresh-lightning-native-local.sh') ||
    !str_contains($prefetch, "'msg_fes:clm'") ||
    !str_contains($prefetch, "'msg_fes:rgb_naturalenhncd'") ||
    !str_contains($prefetch, "'msg_fes:h60b'") ||
    !str_contains($prefetch, 'EumetsatRainfallTileRenderer::recolourPng') ||
    !str_contains($prefetch, 'cloud publication continues') ||
    str_contains($prefetch, 'decode_fci_cloud') ||
    str_contains($prefetch, 'nativeCloudMaskPathsByFrame') ||
    str_contains($prefetch, 'H60BNativeGrid')) {
    throw new RuntimeException('Cloud must use MSG WMS mask plus matching Natural Colour tiles; rain and native lightning remain independent.');
}

if (!str_contains($frames, "foreach (['msg_fes:clm', 'msg_fes:rgb_naturalenhncd'] as \$layerName)") ||
    !str_contains($frames, "\$commonTimes = array_intersect_key(\$layerTimes[0], \$layerTimes[1])") ||
    !str_contains($frames, "ObservedRainfallMatcher::match(\$selectedTimestamps, \$rainCandidateEpochs, 3600)") ||
    !str_contains($frames, "\$wmsCloudSet") ||
    !str_contains($frames, "\$nativeCloudSet") ||
    str_contains($frames, "cloud/latest.json")) {
    throw new RuntimeException('Cloud timestamps must come from the common MSG WMS mask/RGB catalogue, with rain matched separately.');
}

if (!str_contains($tileApi, "EUMETSAT WMS cloud mask") ||
    !str_contains($tileApi, "wms-clm-v1:") ||
    !str_contains($tileApi, "cloudStyleVersion'] ?? 0) !== 19") ||
    !str_contains($tileApi, "natural-colour-enhanced-v1:rgb:") ||
    str_contains($tileApi, 'MTG-FCI CLM NetCDF') ||
    str_contains($tileApi, 'cloud-colour-v18')) {
    throw new RuntimeException('Cloud tile serving must validate the WMS mask/RGB provenance and the restored cache generation.');
}

if (!str_contains($tileApi, "EUMETSAT WMS satellite imagery") ||
    !str_contains($tileApi, "'wms-v2:' . \$rainObservationTime") ||
    !str_contains($tileApi, "(int)\$rainTileSize[0] !== 1024") ||
    str_contains($tileApi, 'H60B native NetCDF')) {
    throw new RuntimeException('Rain tile serving must retain the independent satellite-image source and validation.');
}

if (substr_count($mapJs, 'tileSize: 512') < 2 ||
    str_contains($mapJs, "tiles: [tileUrl.href + '&z={z}&x={x}&y={y}'],\n                                tileSize: 1024")) {
    throw new RuntimeException('Cloud and rainfall map resolution metadata must remain unchanged.');
}

if (!str_contains($health, "latest['msg_fes:clm']") ||
    !str_contains($health, "latest['msg_fes:h60b']") ||
    str_contains($health, "latest['mtg_fci:clm']") ||
    !str_contains($admin, 'EUMETSAT WMS cloud mask (MSG)') ||
    !str_contains($admin, 'MTG-LI lightning worker') ||
    str_contains($admin, 'MTG-FCI acquisition worker') ||
    str_contains($adminApi, "'cloud' => 'cloud-refresh.json'")) {
    throw new RuntimeException('Admin health must describe the restored WMS cloud feed and independent native lightning feed.');
}

echo 'Independent WMS cloud, satellite rainfall and native lightning feed tests passed.' . PHP_EOL;
