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
$analysis = file_get_contents(__DIR__ . '/../app/H60BRainAnalysisService.php');
$downloader = file_get_contents(__DIR__ . '/../app/GitHubH60BDataDownloader.php');
$publisher = file_get_contents(__DIR__ . '/../.github/workflows/h60b-inspect.yml');

assertNativeSatellite(is_string($prefetch) && str_contains($prefetch, 'H60BNativeGridArchive::pathForObservation'), 'Satellite prefetch must attempt an exact native NetCDF observation for each frame.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Satellite precipitation tiles must be rendered from the native H60B grid.');
assertNativeSatellite(str_contains($prefetch, "['precipitation' => null, 'cloud_cover' => 'msg_fes:clm']"), 'The WMS H60B rainfall image must not be used as a satellite precipitation source.');
assertNativeSatellite(!str_contains($prefetch, '$recolourPrecipitation('), 'WMS colour-based rainfall recolouring must not be used.');
assertNativeSatellite(str_contains($prefetch, 'refusing to publish a cloud-only frame'), 'A missing exact native grid must fail publication rather than masquerade as a dry precipitation frame.');
assertNativeSatellite(str_contains($prefetch, '$expectedTilePixels = 512;') && str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Native H60B precipitation tiles must be rendered at the preferred 512px resolution.');
assertNativeSatellite(str_contains($prefetch, '$requestEumetsatPng') && str_contains($prefetch, '[408, 425, 429, 500, 502, 503, 504]') && str_contains($prefetch, 'usleep($delays[$attempt - 1])'), 'Transient EUMETSAT WMS 429/5xx and transport failures must be retried before the atomic prefetch is failed.');
assertNativeSatellite(str_contains($prefetch, '$response = $requestEumetsatPng($url);'), 'Cloud-mask and Natural Colour Enhanced RGB tiles must share the same validated/retrying WMS request path.');
assertNativeSatellite(str_contains($frames, '$availableTimes = array_values(array_filter(') && str_contains($frames, 'isset($nativeTimes[$timestamp])'), 'Prefetch frame selection must intersect EUMETSAT timestamps with exact native H60B archive timestamps.');
assertNativeSatellite(str_contains($frames, "GitHubH60BDataDownloader::download('manifest.json'") && !str_contains($frames, 'raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-data/manifest.json'), 'The H60B manifest must use the GitHub API downloader with a raw-host fallback for shared hosting.');
assertNativeSatellite(is_string($downloader) && str_contains($downloader, 'manifest.json'), 'The GitHub H60B downloader must validate and serve the timestamped archive manifest.');
assertNativeSatellite(is_string($analysis) && str_contains($analysis, 'GitHubH60BDataDownloader::download'), 'The H60B analysis service must use the shared-hosting-safe GitHub API downloader.');
assertNativeSatellite(str_contains($prefetch, 'exact native H60B NetCDF observation is missing'), 'A frame without its exact native H60B grid must not be marked prepared.');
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
assertNativeSatellite(str_contains($publisher, 'frame_count < 8'), 'The publisher should only repeat a bulk history backfill when fewer than eight recent observations remain.');
assertNativeSatellite(str_contains($publisher, 'count=8') && str_contains($publisher, 'Refreshing the eight newest observations'), 'Every rolling H60B publisher run must refresh eight recent NetCDF frames so all four 30-minute map frames can use exact timestamps.');
assertNativeSatellite(is_string($publisher) && str_contains($publisher, 'frame_count < 8') && str_contains($publisher, 'echo "count=20"') && str_contains($publisher, '"$published_frame_count" -ge 16') && str_contains($publisher, '> 20'), 'The published native H60B archive must bootstrap and retain enough 15-minute frames for four hourly fallback observations.');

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

assertNativeSatellite(is_string($analysis) && !str_contains($analysis, 'wms_rendered_image') && !str_contains($analysis, '.png.raw-source.png'), 'The native H60B service must not retain WMS as a rainfall measurement fallback.');

echo "Native NetCDF satellite integration tests passed.\n";
