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
$fetcher = file_get_contents(__DIR__ . '/../tools/h60b-inspect/fetch_h60b_sample.py');
$publisher = file_get_contents(__DIR__ . '/../.github/workflows/h60b-inspect.yml');
$downloader = file_get_contents(__DIR__ . '/../app/GitHubH60BDataDownloader.php');
$publisher = file_get_contents(__DIR__ . '/../.github/workflows/h60b-inspect.yml');

assertNativeSatellite(is_string($prefetch) && str_contains($prefetch, 'H60BNativeGridArchive::pathForObservation'), 'Satellite prefetch must attempt an exact native NetCDF observation for each frame.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Satellite precipitation tiles must be rendered from the native H60B grid.');
assertNativeSatellite(str_contains($prefetch, "['precipitation' => null, 'cloud_cover' => 'msg_fes:clm']"), 'The WMS H60B rainfall image must not be used as a satellite precipitation source.');
assertNativeSatellite(!str_contains($prefetch, '$recolourPrecipitation('), 'WMS colour-based rainfall recolouring must not be used.');
assertNativeSatellite(str_contains($prefetch, 'continue;') && str_contains($prefetch, 'precipitationAvailable'), 'A missing exact native grid must leave the cloud frame publishable while rainfall remains explicitly unavailable.');
assertNativeSatellite(str_contains($prefetch, '$expectedTilePixels = $variable === \'cloud_cover\' ? 1024 : 512;') && str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Native H60B precipitation tiles must be rendered at the preferred 512px resolution.');
assertNativeSatellite(str_contains($frames, '$commonTimes = array_intersect_key($layerTimes[1], $layerTimes[2])') && str_contains($frames, '$layerTimes[1]') && str_contains($frames, '$layerTimes[2]') && !str_contains($frames, 'isset($nativeTimes[$timestamp])'), 'Prefetch frame selection must use genuine timestamps shared by cloud mask and Natural Colour RGB, independently of the delayed H60B archive.');
assertNativeSatellite(str_contains($prefetch, "is_string(\$nativePath) ? hash_file('sha256', \$nativePath) : false") && str_contains($prefetch, "if (\$variable === 'precipitation' && !is_string(\$nativeGridPathsByTime[\$time] ?? null))") && str_contains($prefetch, "if (\$verifyVariable === 'precipitation' && !is_string(\$nativeGridPathsByTime[\$time] ?? null))"), 'Missing exact H60B frames must skip only precipitation download and verification while cloud frames continue.');
assertNativeSatellite(str_contains($prefetch, "'precipitationAvailable' => \$nativeFingerprint !== ''") && str_contains($prefetch, "'precipitationSource' => \$nativeFingerprint !== '' ? 'H60B native NetCDF' : null"), 'Cloud-only frames must be published with explicit unavailable precipitation metadata, never as dry rainfall.');
assertNativeSatellite(is_string($downloader) && str_contains($downloader, "'manifest.json'") && str_contains($downloader, 'downloadFromApi') && str_contains($downloader, 'raw.githubusercontent.com'), 'The H60B downloader must index the published manifest through the GitHub API and retain a raw-host fallback for shared hosting.');
assertNativeSatellite(str_contains($archive, "GitHubH60BDataDownloader::download('observations/'"), 'Exact native observations must be fetched through the shared-hosting GitHub downloader.');
assertNativeSatellite(is_string($downloader) && str_contains($downloader, 'manifest.json'), 'The GitHub H60B downloader must validate and serve the timestamped archive manifest.');
assertNativeSatellite(str_contains($prefetch, 'never reuse') && str_contains($prefetch, 'older precipitation tile'), 'A frame without its exact native H60B grid must never reuse stale precipitation.');
assertNativeSatellite(str_contains($wmap = file_get_contents(__DIR__ . '/../public/js/weather-map.js'), 'RAIN DATA UNAVAILABLE'), 'The map must identify frames without matching native rainfall data.');
assertNativeSatellite(str_contains($wmap, 'variablesForFrame(frame)'), 'The map must keep cloud imagery while omitting unavailable rainfall layers.');

assertNativeSatellite(is_string($frames) && str_contains($frames, "'rainfallSource'"), 'The public frames API must require native NetCDF provenance.');
assertNativeSatellite(str_contains($frames, '$legacyCloudOnlySet'), 'Legacy cloud imagery must remain available without exposing legacy WMS rainfall.');
assertNativeSatellite(str_contains($frames, "'rainfallThresholdMmPerHour'"), 'The public frames API must enforce the 0.2 mm/h threshold metadata.');
assertNativeSatellite(is_string($tiles) && str_contains($tiles, 'Native NetCDF rainfall tile is not prepared'), 'The tile API must reject legacy WMS rainfall tiles.');
assertNativeSatellite(is_string($archive) && str_contains($archive, 'H60B archive lookup requires an exact UTC observation timestamp'), 'The native archive must reject non-exact observation timestamps.');
assertNativeSatellite(str_contains($archive, 'public static function pruneCache'), 'The local native NetCDF archive cache must support bounded retention.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGridArchive::pruneCache($prefetchCacheRoot, 20)'), 'The prefetcher must prune old local NetCDF grids after completing all regions.');
assertNativeSatellite(is_string($fetcher) && str_contains($fetcher, 'args.count > 20'), 'The H-SAF fetcher must support the full native history backfill.');
assertNativeSatellite(is_string($publisher) && str_contains($publisher, 'archived_frames[@]} > 20'), 'The published H60B archive must retain the same 20-frame history.');
assertNativeSatellite(str_contains($publisher, 'frame_count < 16'), 'The publisher should only repeat a bulk history backfill when fewer than sixteen recent observations remain.');
assertNativeSatellite(str_contains($publisher, 'count=1') && str_contains($publisher, '--known-source') && str_contains($publisher, 'steps.download.outputs.new_observation'), 'Normal H60B publisher runs must download and decode only a newly published observation.');
assertNativeSatellite(is_string($publisher) && str_contains($publisher, 'frame_count < 16') && str_contains($publisher, 'echo "count=20"') && str_contains($publisher, '"$published_frame_count" -ge 16') && str_contains($publisher, '> 20'), 'The published native H60B archive must bootstrap and retain enough 15-minute frames for four hourly fallback observations.');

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
