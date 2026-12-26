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
$wmap = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
$homeSync = file_get_contents(__DIR__ . '/../tools/h60b-home-server/sync-h60b-to-cpanel.sh');
$ingest = file_get_contents(__DIR__ . '/../public/api/rain-server-ingest.php');
$timeline = file_get_contents(__DIR__ . '/../public/api/rain-server-timeline.php');
$status = file_get_contents(__DIR__ . '/../public/api/rain-server-status.php');
$relayWorkflow = file_get_contents(__DIR__ . '/../.github/workflows/h60b-source-relay.yml');
$decoderSource = file_get_contents(__DIR__ . '/../tools/h60b-inspect/native/decode_h60b.c');

assertNativeSatellite(is_string($prefetch) && str_contains($prefetch, 'H60BNativeGridArchive::pathForObservation'), 'Satellite prefetch must validate exact native NetCDF observations.');
assertNativeSatellite(str_contains($prefetch, 'ObservedFrameTimeline::select($rainServerTimelineTimes, $exactRainTimes'), 'The prefetcher must select the rolling timeline from exact uploaded H60B matches.');
assertNativeSatellite(str_contains($prefetch, 'rain-server-timeline.json') && str_contains($prefetch, 'selected_times'), 'The existing cPanel prefetch job must consume the home-server timeline manifest.');
assertNativeSatellite(str_contains($prefetch, 'if (!$rainServerTimelineValid)'), 'The legacy H60B worker must be bypassed when the authenticated home-server timeline is valid.');
assertNativeSatellite(str_contains($prefetch, 'refresh-lightning-native-local.sh'), 'The independent lightning refresh must remain wired.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Satellite precipitation tiles must be rendered from the native H60B grid.');
assertNativeSatellite(str_contains($prefetch, "['precipitation' => null, 'cloud_cover' => 'msg_fes:clm']"), 'The WMS H60B rainfall image must not be used as a satellite precipitation source.');
assertNativeSatellite(!str_contains($prefetch, '$recolourPrecipitation('), 'WMS colour-based rainfall recolouring must not be used.');
assertNativeSatellite(str_contains($prefetch, '$expectedTilePixels = $variable === \'cloud_cover\' ? 1024 : 512;') && str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Native H60B precipitation tiles must retain the existing preferred resolution.');
assertNativeSatellite(str_contains($prefetch, '$nativeGridObservationTimesByFrame[$cloudTime] = $validFingerprint ? $cloudTime : null;'), 'Rain metadata must use the cloud timestamp itself, never a different observation timestamp.');
assertNativeSatellite(!str_contains($prefetch, '$nativeCandidatesByEpoch') && !str_contains($prefetch, 'foreach ([3600, 1800] as $rainCadenceSeconds)'), 'Nearest-time and cadence-substitution H60B matching must be removed.');
assertNativeSatellite(!str_contains($prefetch, 'abs($candidate') && !str_contains($prefetch, '> 3600'), 'No time-tolerance matching may remain in the rain-frame selector.');
assertNativeSatellite(str_contains($prefetch, "'precipitationAvailable' => \$nativeFingerprint !== ''") && str_contains($prefetch, "'precipitationSource' => \$nativeFingerprint !== '' ? 'H60B native NetCDF' : null"), 'Cloud-only frames must be published with explicit unavailable precipitation metadata.');
assertNativeSatellite(str_contains($prefetch, "if (\$variable === 'precipitation' && !is_string(\$nativeGridPathsByTime[\$time] ?? null))"), 'A frame without its exact native H60B grid must skip the precipitation tile pass.');

assertNativeSatellite(is_string($frames) && str_contains($frames, "'sourceMode' => 'cloud-catalogue'") && str_contains($frames, "'cloudTimes' => \$catalogueTimes"), 'The public cloud catalogue must expose genuine cloud timestamps for selective H60B retrieval.');
assertNativeSatellite(str_contains($frames, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($frames, 'hash_equals'), 'The home-server cloud catalogue must be protected by the shared token.');
assertNativeSatellite(str_contains($homeSync, 'X-GaugeIQ-Rain-Token: $GAUGEIQ_RAIN_SERVER_TOKEN'), 'The home server must authenticate cloud catalogue retrieval.');
assertNativeSatellite(str_contains($frames, '$candidateRainAge === 0 && $candidateRainTime === $time'), 'The public frames API must reject every non-exact precipitation timestamp.');
assertNativeSatellite(str_contains($frames, '$expectedCount < 1 || $expectedCount > 4') && str_contains($frames, '$expectedPublishedCount < 1 || $expectedPublishedCount > 4'), 'The public API must accept partial published frame sets.');
assertNativeSatellite(is_string($tiles) && str_contains($tiles, 'Native NetCDF rainfall tile is not prepared'), 'The tile API must reject legacy WMS rainfall tiles.');
assertNativeSatellite(str_contains($tiles, "(\$marker['precipitationObservationTime'] ?? null) === \$time") && str_contains($tiles, "(int)(\$marker['precipitationAgeMinutes'] ?? -1) === 0"), 'The tile API must serve precipitation only for exact timestamp matches.');
assertNativeSatellite(is_string($wmap) && str_contains($wmap, 'schedule.frames.length < 1 || schedule.frames.length > 4') && str_contains($wmap, 'frames.length < 1 || frames.length > 4'), 'The map must accept one to four genuine frames.');

assertNativeSatellite(is_string($homeSync) && str_contains($homeSync, '--ftp-pasv --netrc-file'), 'The home server must use passive H-SAF FTP with a private netrc file.');
assertNativeSatellite(is_string($decoderSource) && str_contains($decoderSource, 'int has_bounds=argc==8;') && str_contains($decoderSource, 'o.xy.x>=min_lon'), 'The native decoder must clip H60B points to the configured GaugeIQ region bounds.');
assertNativeSatellite(str_contains($decoderSource, 'if (!metadata_found) return;') && str_contains($decoderSource, 'NetCDF observation-time metadata does not match the filename timestamp'), 'Explicit H60B observation metadata must match the filename, while files without separate observation metadata use the documented filename timestamp.');
assertNativeSatellite(str_contains($decoderSource, 'verify_observation_metadata(ncid, epoch)') && str_contains($decoderSource, 'time_coverage_start'), 'The native decoder must verify the filename timestamp against NetCDF observation-time metadata.');
assertNativeSatellite(str_contains($decoderSource, 'fabs(seconds - rounded_seconds) > 0.000001'), 'The NetCDF time coordinate must match the filename to whole-second precision.');
assertNativeSatellite(str_contains($homeSync, 'REGION_MIN_LON') && str_contains($homeSync, 'REGION_MAX_LAT'), 'The home server must derive clipping bounds from the authenticated cloud catalogue.');
assertNativeSatellite(str_contains($homeSync, 'required=$((anchor - slot * 3600))') && str_contains($homeSync, 'product="${RAIN_FILE_BY_EPOCH[$epoch]:-}"'), 'The home server must select the newest cloud sequence at one-hour intervals and pair H60B only when the identical epoch exists.');
assertNativeSatellite(!str_contains($homeSync, 'github.com') && !str_contains($homeSync, 'python'), 'The production home rain-server path must not depend on GitHub or Python.');
assertNativeSatellite(str_contains($homeSync, 'acquisition_failed=true') && str_contains($homeSync, 'if (( paired_count > 0 )); then'), 'Failed acquisition must preserve the last published timeline and local last-good archives.');
assertNativeSatellite(is_string($relayWorkflow) && !str_contains($relayWorkflow, 'schedule:') && !str_contains($relayWorkflow, 'push:'), 'GitHub H60B relay must not run automatically; the home server is the sole acquisition path.');

assertNativeSatellite(is_string($ingest) && str_contains($ingest, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($ingest, 'hash_equals'), 'Native archive ingestion must require shared-token authentication.');
assertNativeSatellite(str_contains($ingest, 'H60BNativeGridArchive::validateArchive($temporaryPath, $time)') && str_contains($ingest, 'rename($temporaryPath, $targetPath)'), 'Only validated exact-time archives may be atomically published.');
assertNativeSatellite(is_string($timeline) && str_contains($timeline, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($timeline, 'hash_equals'), 'Timeline publication must require shared-token authentication.');
assertNativeSatellite(is_string($status) && str_contains($status, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($status, 'hash_equals') && str_contains($status, 'RainServerLogger::log'), 'Home-sync failure diagnostics must be authenticated and written to GaugeIQ visible logs.');
assertNativeSatellite(str_contains($homeSync, 'GAUGEIQ_RAIN_STATUS_URL') && str_contains($homeSync, 'trap report_sync_exit EXIT'), 'The home server must report failed sync phases to GaugeIQ before cleanup.');
assertNativeSatellite(str_contains($timeline, '!== 3600') && str_contains($timeline, 'H60BNativeGridArchive::validateArchive($archivePath, $time)'), 'The timeline endpoint must enforce exact hourly spacing and validate every paired rain archive.');

assertNativeSatellite(is_string($archive) && str_contains($archive, 'H60B archive lookup requires an exact UTC observation timestamp'), 'The native archive must reject non-exact observation timestamps.');
assertNativeSatellite(str_contains($archive, 'public static function validateArchive'), 'The ingest endpoint must be able to validate a staged native archive.');
assertNativeSatellite(str_contains($archive, 'public static function pruneCache'), 'The local native NetCDF archive cache must support bounded retention.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGridArchive::pruneCache($prefetchCacheRoot, 4, $exactRainTimes)'), 'The prefetcher must retain four local grids while protecting every active exact-match rain frame.');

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

$protectedCacheRoot = sys_get_temp_dir() . '/gaugeiq-native-protected-' . bin2hex(random_bytes(5));
$protectedDirectory = $protectedCacheRoot . '/native/observations';
if (!mkdir($protectedDirectory, 0750, true) && !is_dir($protectedDirectory)) {
    throw new RuntimeException('Could not create protected native H60B retention fixture.');
}
$protectedNames = [
    '20261219T1000Z.h60b.gz',
    '20261219T1015Z.h60b.gz',
    '20261219T1030Z.h60b.gz',
    '20261219T1045Z.h60b.gz',
    '20261219T1100Z.h60b.gz',
    '20261219T1115Z.h60b.gz',
];
foreach ($protectedNames as $name) file_put_contents($protectedDirectory . '/' . $name, 'fixture');
try {
    H60BNativeGridArchive::pruneCache($protectedCacheRoot, 4, ['2026-12-19T10:00:00Z']);
    $remaining = glob($protectedDirectory . '/*.h60b.gz') ?: [];
    assertNativeSatellite(count($remaining) === 4, 'Protected native H60B frames must be retained within the rolling cache limit.');
    assertNativeSatellite(is_file($protectedDirectory . '/20261219T1000Z.h60b.gz'), 'The active published H60B frame must survive pruning even when older than other cached observations.');
    assertNativeSatellite(!is_file($protectedDirectory . '/20261219T1015Z.h60b.gz') && !is_file($protectedDirectory . '/20261219T1030Z.h60b.gz'), 'Only unreferenced older native H60B frames may be pruned.');
} finally {
    foreach (glob($protectedDirectory . '/*.h60b.gz') ?: [] as $file) @unlink($file);
    @rmdir($protectedDirectory);
    @rmdir(dirname($protectedDirectory));
    @rmdir($protectedCacheRoot);
}

echo "Native NetCDF rolling timeline integration tests passed.\n";
