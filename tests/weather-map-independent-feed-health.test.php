<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frames = file_get_contents($root . '/public/api/weather-map-frames.php');
$health = file_get_contents($root . '/public/js/admin-eumetsat-health.js');
$admin = file_get_contents($root . '/public/admin.php');
$prefetch = file_get_contents($root . '/cron/prefetch-eumetsat-observations.php');
$tileApi = file_get_contents($root . '/public/api/weather-map-observation-tile.php');

if (!is_string($frames) || !is_string($health) || !is_string($admin) || !is_string($prefetch) || !is_string($tileApi)) {
    throw new RuntimeException('Could not read independent satellite feed health sources.');
}

if (str_contains($prefetch, "\$_GET['selected_times'] =") ||
    str_contains($prefetch, 'rain-server-timeline.json') ||
    str_contains($prefetch, 'H60BNativeGrid') ||
    str_contains($prefetch, 'H60BNativeGridArchive') ||
    !str_contains($prefetch, 'EumetsatRainfallTileRenderer::recolourPng') ||
    !str_contains($prefetch, "'layers' => \$layer") ||
    !str_contains($prefetch, "'time' => \$variable === 'precipitation' ? \$rainObservationTime : \$time") ||
    !str_contains($prefetch, '$rainFailedByTime[$time] = true;') ||
    !str_contains($prefetch, 'cloud publication continues') ||
    !str_contains($prefetch, "'/precipitation/' . \$rainDateForPath->format('YmdHi')")) {
    throw new RuntimeException('The prefetcher must publish cloud frames independently and restore rainfall WMS tiles without the H60B NetCDF/home-server path.');
}

if (!str_contains($frames, 'ObservedRainfallMatcher::match($selectedTimestamps, $rainCandidateEpochs, 3600)') ||
    !str_contains($frames, "'precipitationObservationTime' => isset(\$rainMatches[\$selected])")) {
    throw new RuntimeException('Cloud frames must carry independent rainfall image timestamps matched within one hour.');
}

if (!str_contains($frames, '$rainLayerName = \'msg_fes:h60b\';') ||
    !str_contains($frames, '$layerLatestTimestamps[$rainLayerName] = gmdate')) {
    throw new RuntimeException('The optional rainfall WMS observation must be reported independently.');
}
if (!str_contains($frames, 'missing/late rainfall layer') ||
    !str_contains($frames, '$commonTimes = array_intersect_key($layerTimes[0], $layerTimes[1]);')) {
    throw new RuntimeException('Rainfall catalogue availability must not control cloud frame selection.');
}
if (!str_contains($tileApi, "EUMETSAT WMS satellite imagery") ||
    !str_contains($tileApi, "'wms-v2:' . \$rainObservationTime") ||
    !str_contains($tileApi, "'/precipitation/' . \$rainDateForPath->format('YmdHi')") ||
    !str_contains($tileApi, "(int)\$rainTileSize[0] !== 1024") ||
    str_contains($tileApi, 'H60B native NetCDF')) {
    throw new RuntimeException('Rain tile API must validate the restored satellite-image source, timestamp and tile dimensions.');
}

if (!str_contains($health, "latest['msg_fes:clm']") ||
    !str_contains($health, "latest['msg_fes:h60b']") ||
    str_contains($health, 'sharedAge') ||
    str_contains($health, 'timestamp-matched frames')) {
    throw new RuntimeException('Admin feed health must report independent cloud and rainfall freshness.');
}
if (!str_contains($admin, 'Precipitation (satellite imagery)') ||
    !str_contains($admin, 'Cloud and precipitation freshness are measured independently') ||
    !str_contains($admin, 'eumetsatHealthChecked')) {
    throw new RuntimeException('Admin health labels must describe the independent satellite feed architecture.');
}

echo 'Independent satellite feed health tests passed.' . PHP_EOL;
