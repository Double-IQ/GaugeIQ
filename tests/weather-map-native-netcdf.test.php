<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BNativeGridArchive.php';

function assertNativeSatellite(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$prefetch = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
$frames = file_get_contents(__DIR__ . '/../public/api/weather-map-frames.php');
$tiles = file_get_contents(__DIR__ . '/../public/api/weather-map-observation-tile.php');
$archive = file_get_contents(__DIR__ . '/../app/H60BNativeGridArchive.php');
$h60bWorker = file_get_contents(__DIR__ . '/../cron/refresh-h60b-native-local.sh');
$h60bRelayWorkflow = file_get_contents(__DIR__ . '/../.github/workflows/h60b-source-relay.yml');

assertNativeSatellite(is_string($prefetch) && str_contains($prefetch, 'H60BNativeGridArchive::pathForObservation'), 'Satellite prefetch must attempt an exact native NetCDF observation for each frame.');
assertNativeSatellite(!str_contains($archive, 'GitHubH60BDataDownloader') && !str_contains($archive, 'raw.githubusercontent.com'), 'H60B archive lookup must never depend on GitHub.');
assertNativeSatellite(!str_contains($prefetch, 'github_actions') && !str_contains($prefetch, 'GitHubH60BDataDownloader'), 'Satellite prefetch must not use GitHub credentials or a remote H60B archive.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Satellite precipitation tiles must be rendered from the native H60B grid.');
assertNativeSatellite(str_contains($prefetch, "['precipitation' => null, 'cloud_cover' => 'msg_fes:clm']"), 'The WMS H60B rainfall image must not be used as a satellite precipitation source.');
assertNativeSatellite(!str_contains($prefetch, '$recolourPrecipitation('), 'WMS colour-based rainfall recolouring must not be used.');
assertNativeSatellite(str_contains($prefetch, 'continue;') && str_contains($prefetch, 'precipitationAvailable'), 'A missing exact native grid must leave the cloud frame publishable while rainfall remains explicitly unavailable.');
assertNativeSatellite(str_contains($prefetch, '$expectedTilePixels = $variable === \'cloud_cover\' ? 1024 : 512;') && str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Native H60B precipitation tiles must be rendered at the preferred 512px resolution.');
assertNativeSatellite(str_contains($frames, "foreach (['msg_fes:clm', 'msg_fes:rgb_naturalenhncd'] as \$layerName)") && !str_contains($frames, "foreach (['msg_fes:h60b', 'msg_fes:clm', 'msg_fes:rgb_naturalenhncd'] as \$layerName)"), 'Only cloud mask and Natural Colour RGB may be mandatory catalogue layers; H60B must not gate cloud discovery.');
assertNativeSatellite(str_contains($frames, '$commonTimes = array_intersect_key($layerTimes[0], $layerTimes[1])') && str_contains($frames, '$layerTimes[0]') && str_contains($frames, '$layerTimes[1]') && !str_contains($frames, '$rainTimestampSet'), 'Cloud animation selection must use genuine timestamps shared by cloud mask and Natural Colour RGB, independently of H60B availability.');
assertNativeSatellite(str_contains($prefetch, '$h60bCandidateTimes') && str_contains($prefetch, 'for ($offset = -3600; $offset <= 3600; $offset += 900)'), 'H60B must search quarter-hour candidates across the +/-60-minute window around every cloud frame.');
assertNativeSatellite(str_contains($prefetch, '$nativeGridObservationTimesByFrame') && str_contains($prefetch, '$age === $best[\'age\'] && $candidate[\'epoch\'] < $best[\'epoch\']'), 'Each cloud frame must use its nearest available H60B observation, with deterministic earlier-time tie-breaking.');
assertNativeSatellite(str_contains($prefetch, "'precipitationObservationTime'") && str_contains($frames, "'precipitationObservationTime'"), 'Published frame metadata must expose the actual H60B observation timestamp separately from cloud time.');
assertNativeSatellite(is_string($h60bWorker) && str_contains($h60bWorker, 'GAUGEIQ_H60B_CANDIDATE_TIMES') && str_contains($h60bWorker, '(00|15|30|45)'), 'The H60B worker must retrieve exact quarter-hour candidate observations.');
assertNativeSatellite(is_string($h60bRelayWorkflow) && str_contains($h60bRelayWorkflow, 'cron: "24,54 * * * *"'), 'The H60B source relay must start fifteen minutes before the cPanel :09/:39 refreshes.');
assertNativeSatellite(is_string($h60bWorker) && str_contains($h60bWorker, 'source manifest is stale') && str_contains($h60bWorker, 'sleep 60') && str_contains($h60bWorker, 'manifest.retry.json'), 'The cPanel H60B worker must retry a stale relay manifest once after a short wait.');
assertNativeSatellite(str_contains($prefetch, "\$nativeGridPathsByTime[\$cloudTime] = \$best['path'] ?? null") && str_contains($prefetch, "if (\$variable === 'precipitation' && !is_string(\$nativeGridPathsByTime[\$time] ?? null))") && str_contains($prefetch, "if (\$verifyVariable === 'precipitation' && !is_string(\$nativeGridPathsByTime[\$time] ?? null))"), 'Missing H60B matches must skip only precipitation download and verification while cloud frames continue.');
assertNativeSatellite(str_contains($prefetch, "'precipitationAvailable' => \$nativeFingerprint !== ''") && str_contains($prefetch, "'precipitationSource' => \$nativeFingerprint !== '' ? 'H60B native NetCDF' : null"), 'Cloud-only frames must be published with explicit unavailable precipitation metadata, never as dry rainfall.');
assertNativeSatellite(str_contains($prefetch, 'never reuse') && str_contains($prefetch, 'older precipitation tile'), 'A frame without its exact native H60B grid must never reuse stale precipitation.');
assertNativeSatellite(str_contains($wmap = file_get_contents(__DIR__ . '/../public/js/weather-map.js'), 'RAIN DATA UNAVAILABLE'), 'The map must identify frames without matching native rainfall data.');
assertNativeSatellite(str_contains($wmap, 'variablesForFrame(frame)'), 'The map must keep cloud imagery while omitting unavailable rainfall layers.');

assertNativeSatellite(is_string($frames) && str_contains($frames, "'rainfallSource'"), 'The public frames API must require native NetCDF provenance.');
assertNativeSatellite(str_contains($frames, 'Cloud-frame publication is authoritative') && str_contains($frames, '$rainfallValid') && str_contains($frames, 'if ($rainfallValid)'), 'Invalid or missing optional H60B metadata must suppress rainfall only and must never reject a valid cloud frame set.');
assertNativeSatellite(!str_contains($frames, '!$nativeRainMarkerValid') && !str_contains($frames, '(!$nativeNetcdfSet && !$legacyCloudOnlySet)'), 'Cloud-frame availability must not depend on native rainfall provenance.');
assertNativeSatellite(str_contains($frames, "'rainfallThresholdMmPerHour'"), 'The public frames API must enforce the 0.2 mm/h threshold metadata.');
assertNativeSatellite(is_string($tiles) && str_contains($tiles, 'Native NetCDF rainfall tile is not prepared'), 'The tile API must reject legacy WMS rainfall tiles.');
assertNativeSatellite(is_string($archive) && str_contains($archive, 'H60B archive lookup requires an exact UTC observation timestamp'), 'The native archive must reject non-exact observation timestamps.');
assertNativeSatellite(str_contains($archive, 'public static function pruneCache'), 'The local native NetCDF archive cache must support bounded retention.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGridArchive::pruneCache($prefetchCacheRoot, 4)'), 'The prefetcher must retain only the four newest local NetCDF grids after completing all regions.');

$cacheRoot = sys_get_temp_dir() . '/gaugeiq-native-cache-' . bin2hex(random_bytes(5));
$observationDirectory = $cacheRoot . '/native/observations';
if (!mkdir($observationDirectory, 0750, true) && !is_dir($observationDirectory)) {
    throw new RuntimeException('Could not create native NetCDF cache retention fixture.');
}
for ($index = 0; $index < 15; $index++) {
    $name = sprintf('20261219T%04dZ.h60b.gz', 1000 + ($index * 5));
    file_put_contents($observationDirectory . '/' . $name, 'fixture');
}
try {
    H60BNativeGridArchive::pruneCache($cacheRoot, 8);
    $remaining = glob($observationDirectory . '/*.h60b.gz') ?: [];
    sort($remaining, SORT_STRING);
    assertNativeSatellite(count($remaining) === 8, 'Native NetCDF local cache retention must keep only the configured newest frames.');
    assertNativeSatellite(str_ends_with($remaining[0], '20261219T1035Z.h60b.gz'), 'Native NetCDF cache retention must prune oldest frames first.');
} finally {
    foreach (glob($observationDirectory . '/*.h60b.gz') ?: [] as $file) @unlink($file);
    @rmdir($observationDirectory);
    @rmdir(dirname($observationDirectory));
    @rmdir($cacheRoot);
}


echo "Native NetCDF satellite integration tests passed.\n";
