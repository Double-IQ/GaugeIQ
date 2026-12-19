<?php
declare(strict_types=1);

function assertNativeSatellite(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$prefetch = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
$frames = file_get_contents(__DIR__ . '/../public/api/weather-map-frames.php');
$tiles = file_get_contents(__DIR__ . '/../public/api/weather-map-observation-tile.php');
$archive = file_get_contents(__DIR__ . '/../app/H60BNativeGridArchive.php');
$analysis = file_get_contents(__DIR__ . '/../app/H60BRainAnalysisService.php');

assertNativeSatellite(is_string($prefetch) && str_contains($prefetch, 'H60BNativeGridArchive::pathForObservation'), 'Satellite prefetch must resolve an exact native NetCDF observation for every frame.');
assertNativeSatellite(str_contains($prefetch, 'H60BNativeGrid::renderTiles'), 'Satellite precipitation tiles must be rendered from the native H60B grid.');
assertNativeSatellite(str_contains($prefetch, "['precipitation' => null, 'cloud_cover' => 'msg_fes:clm']"), 'The WMS H60B rainfall image must not be used as a satellite precipitation source.');
assertNativeSatellite(!str_contains($prefetch, '$recolourPrecipitation('), 'WMS colour-based rainfall recolouring must not be used.');
assertNativeSatellite(str_contains($prefetch, '$makeTransparentRainTile(1024)'), 'Frames without exact NetCDF observations must use transparent rainfall tiles, not WMS rainfall.');
assertNativeSatellite(str_contains($wmap = file_get_contents(__DIR__ . '/../public/js/weather-map.js'), 'RAIN DATA UNAVAILABLE'), 'The map must identify frames without matching native rainfall data.');
assertNativeSatellite(str_contains($wmap, 'variablesForFrame(frame)'), 'The map must keep cloud imagery while omitting unavailable rainfall layers.');

assertNativeSatellite(is_string($frames) && str_contains($frames, "'rainfallSource'"), 'The public frames API must require native NetCDF provenance.');
assertNativeSatellite(str_contains($frames, '$legacyCloudOnlySet'), 'Legacy cloud imagery must remain available without exposing legacy WMS rainfall.');
assertNativeSatellite(str_contains($frames, "'rainfallThresholdMmPerHour'"), 'The public frames API must enforce the 0.2 mm/h threshold metadata.');
assertNativeSatellite(is_string($tiles) && str_contains($tiles, 'Native NetCDF rainfall tile is not prepared'), 'The tile API must reject legacy WMS rainfall tiles.');
assertNativeSatellite(is_string($archive) && str_contains($archive, 'H60B archive lookup requires an exact UTC observation timestamp'), 'The native archive must reject non-exact observation timestamps.');

echo "Native NetCDF satellite integration tests passed.\n";

assertNativeSatellite(is_string($analysis) && !str_contains($analysis, 'wms_rendered_image') && !str_contains($analysis, '.png.raw-source.png'), 'The native H60B service must not retain WMS as a rainfall measurement fallback.');
