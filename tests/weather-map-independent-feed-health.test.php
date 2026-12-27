<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$frames = file_get_contents($root . '/public/api/weather-map-frames.php');
$health = file_get_contents($root . '/public/js/admin-eumetsat-health.js');
$admin = file_get_contents($root . '/public/admin.php');
$prefetch = file_get_contents($root . '/cron/prefetch-eumetsat-observations.php');
$cloudWorker = file_get_contents($root . '/cron/refresh-cloud-native-local.sh');
$lightningWorker = file_get_contents($root . '/cron/refresh-lightning-native-local.sh');
$tileApi = file_get_contents($root . '/public/api/weather-map-observation-tile.php');
$adminApi = file_get_contents($root . '/public/api/admin-eumetsat-prefetch.php');
$mapJs = file_get_contents($root . '/public/js/weather-map.js');

if (!is_string($frames) || !is_string($health) || !is_string($admin) || !is_string($prefetch) || !is_string($cloudWorker) || !is_string($lightningWorker) || !is_string($tileApi) || !is_string($adminApi) || !is_string($mapJs)) {
    throw new RuntimeException('Could not read independent satellite feed health sources.');
}

if (!str_contains($cloudWorker, '"last_success_at"') ||
    !str_contains($lightningWorker, '"last_success_at"') ||
    !str_contains($lightningWorker, '"source_coverage_end"') ||
    !str_contains($lightningWorker, '"detection_count"') ||
    !str_contains($health, 'worker?.last_success_at') ||
    !str_contains($health, 'worker?.source_coverage_end')) {
    throw new RuntimeException('Admin worker health must retain last-success times and MTG-LI source coverage freshness independently of the latest attempt.');
}

// PHP date-format strings must contain single escaped separators. Double escapes
// emit literal backslashes or make ISO timestamps fail strict parsing.
foreach ([$frames, $tileApi, $prefetch] as $source) {
    if (str_contains($source, "Y-m-d\\\\TH:i:s\\\\Z")) {
        throw new RuntimeException('Observed map ISO timestamp formats must use single backslash escapes.');
    }
}

if (!str_contains($cloudWorker, 'eumdac-cloud') ||
    !str_contains($lightningWorker, 'eumdac-lightning') ||
    !str_contains($cloudWorker, 'EO:EUM:DAT:0678') ||
    !str_contains($cloudWorker, 'EUMDAC_USER') ||
    !str_contains($cloudWorker, 'EUMDAC_PW') ||
    !str_contains($cloudWorker, 'decode_fci_cloud') ||
    !str_contains($cloudWorker, 'publish_cloud_catalogue.php') ||
    !str_contains($cloudWorker, 'extract_product_archives.php') ||
    !str_contains($cloudWorker, 'if [[ -s "$final_path" ]]') ||
    !str_contains($cloudWorker, 'CACHED_VALID_BY_EPOCH') ||
    str_contains($cloudWorker, 'github.com') ||
    str_contains($cloudWorker, 'ftp://') ||
    str_contains($cloudWorker, 'H60B') ||
    str_contains($cloudWorker, 'Cloudflare')) {
    throw new RuntimeException('MTG-FCI cloud acquisition must use direct authenticated EUMDAC, reuse validated local products, and have no FTP/GitHub/Cloudflare runtime relay.');
}

if (str_contains($prefetch, "\$_GET['selected_times'] =") ||
    str_contains($prefetch, 'rain-server-timeline.json') ||
    str_contains($prefetch, 'H60BNativeGrid') ||
    str_contains($prefetch, 'H60BNativeGridArchive') ||
    str_contains($prefetch, "'msg_fes:clm'") ||
    !str_contains($prefetch, 'EumetsatRainfallTileRenderer::recolourPng') ||
    !str_contains($prefetch, 'EumetsatCloudTileRenderer::maskToPng') ||
    !str_contains($prefetch, 'refresh-cloud-native-local.sh') ||
    !str_contains($prefetch, 'refresh-lightning-native-local.sh') ||
    !str_contains($prefetch, '$rainFailedByTime[$time] = true;') ||
    !str_contains($prefetch, 'cloud publication continues') ||
    !str_contains($prefetch, "'/precipitation/' . \$rainDateForPath->format('YmdHi')")) {
    throw new RuntimeException('The prefetcher must acquire cloud and lightning independently, use native FCI cloud masks, and restore optional rainfall WMS tiles.');
}

if (!str_contains($frames, '$cloudDelta = $cloudEpoch - $previousCloudEpoch;') ||
    !str_contains($frames, 'abs($cloudDelta) !== $cloudCadence') ||
    !str_contains($frames, '$cloudDirection !== $cloudCadenceDirection') ||
    !str_contains($frames, 'newest-first frames')) {
    throw new RuntimeException('Native cloud catalogue validation must accept consistent newest-first cadence while rejecting gaps and mixed ordering.');
}

if (!str_contains($frames, "EO:EUM:DAT:0678") ||
    !str_contains($frames, "\$directory . '/cloud/latest.json'") ||
    !str_contains($frames, "'MTG-FCI CLM NetCDF'") ||
    !str_contains($frames, "ObservedRainfallMatcher::match(\$candidateSequence, \$rgbCandidateEpochs, 600)") ||
    !str_contains($frames, "ObservedRainfallMatcher::match(\$selectedTimestamps, \$rainCandidateEpochs, 3600)") ||
    !str_contains($frames, "'cloudProductPath' => \$cloudProduct['productPath']") ||
    str_contains($frames, "\$commonTimes = array_intersect_key")) {
    throw new RuntimeException('Cloud frames must be selected from native FCI NetCDF products, RGB matched within ten minutes, and rainfall matched independently within one hour.');
}

if (!str_contains($frames, "\$rainLayerName = 'msg_fes:h60b';") ||
    !str_contains($frames, "\$layerLatestTimestamps[\$rainLayerName] = gmdate")) {
    throw new RuntimeException('The optional rainfall WMS observation must be reported independently.');
}
if (str_contains($tileApi, 'msg_fes:clm') ||
    !str_contains($tileApi, "MTG-FCI CLM NetCDF") ||
    str_contains($tileApi, ".cloud-colour-v15") ||
    !str_contains($tileApi, ".cloud-colour-v16") ||
    !str_contains($tileApi, "cloudStyleVersion")) {
    throw new RuntimeException('Cloud tile API must serve only prepared native MTG-FCI tiles with current product/RGB provenance.');
}

if (!str_contains($frames, '$legacyCloudSet') ||
    !str_contains($frames, 'Legacy prepared cloud tiles') ||
    !str_contains($tileApi, '.cloud-colour-v14') ||
    !str_contains($tileApi, "Legacy cloud tile is no longer part of the published last-good set")) {
    throw new RuntimeException('The previous complete cloud tile set must remain readable until the first complete native FCI set publishes.');
}

if (!str_contains($tileApi, "EUMETSAT WMS satellite imagery") ||
    !str_contains($tileApi, "'wms-v2:' . \$rainObservationTime") ||
    !str_contains($tileApi, "'/precipitation/' . \$rainDateForPath->format('YmdHi')") ||
    !str_contains($tileApi, "(int)\$rainTileSize[0] !== 1024") ||
    str_contains($tileApi, 'H60B native NetCDF')) {
    throw new RuntimeException('Rain tile API must validate the restored satellite-image source, timestamp and tile dimensions.');
}

// The API serves the fixed z2 logical tile grid; retain 512px MapLibre tile metadata.
if (substr_count($mapJs, 'tileSize: 512') !== 2 ||
    str_contains($mapJs, "tiles: [tileUrl.href + '&z={z}&x={x}&y={y}'],\n                                tileSize: 1024") ||
    str_contains($mapJs, "tiles: [urls[index] + '&z={z}&x={x}&y={y}'],\n                    tileSize: 1024")) {
    throw new RuntimeException('Prepared cloud and rainfall raster sources must retain the 512px logical tile grid.');
}

if (!str_contains($health, "latest['mtg_fci:clm']") ||
    !str_contains($health, "latest['msg_fes:h60b']") ||
    str_contains($health, 'sharedAge') ||
    str_contains($health, 'timestamp-matched frames')) {
    throw new RuntimeException('Admin feed health must report independent cloud and rainfall freshness.');
}
if (!str_contains($admin, 'Precipitation (satellite imagery)') ||
    !str_contains($admin, 'MTG-FCI cloud mask (NetCDF)') ||
    !str_contains($admin, 'eumetsatCloudWorkerState') ||
    !str_contains($admin, 'eumetsatLightningWorkerState') ||
    !str_contains($admin, 'Cloud and precipitation freshness are measured independently') ||
    !str_contains($admin, 'eumetsatHealthChecked') ||
    !str_contains($adminApi, 'cloud-refresh.json') ||
    !str_contains($adminApi, 'lightning-refresh.json') ||
    !str_contains($health, 'api/admin-eumetsat-prefetch.php')) {
    throw new RuntimeException('Admin health labels must describe the independent satellite feed architecture.');
}

echo 'Independent satellite feed health tests passed.' . PHP_EOL;
