<?php
declare(strict_types=1);

function assertRetiredRadar(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = dirname(__DIR__);
$dashboard = file_get_contents($root . '/public/index.php');
$dashboardJs = file_get_contents($root . '/public/js/app.js');
$dashboardCss = file_get_contents($root . '/public/css/app.css');
$monitor = file_get_contents($root . '/cron/check-pressure.php');
$admin = file_get_contents($root . '/public/admin.php');
$adminHealth = file_get_contents($root . '/public/js/admin-eumetsat-health.js');
$weatherMapJs = file_get_contents($root . '/public/js/weather-map.js');
$productionWorkflow = file_get_contents($root . '/.github/workflows/production-satellite-view-smoke.yml');

assertRetiredRadar(!str_contains($dashboard, 'rainfallRadar') && !str_contains($dashboard, 'rainfall-radar'), 'No Rain Radar markup or PHP rendering must remain on the dashboard.');
assertRetiredRadar(!str_contains($dashboard, 'rainfallRadarScanData'), 'The dashboard must not embed retired radar forecast data.');
assertRetiredRadar(!str_contains($dashboardJs, 'rainfallRadar'), 'The dashboard JavaScript must not initialise retired radar controls or rendering.');
assertRetiredRadar(!str_contains($dashboardCss, 'rainfall-radar'), 'The dashboard stylesheet must not retain retired radar card styles.');
assertRetiredRadar(!str_contains($monitor, 'WeatherMapRainfallNowcastService'), 'The scheduled monitor must not refresh the retired ECMWF radar.');
assertRetiredRadar(!str_contains($monitor, 'evaluateEcmwfRainfallOutlookAlert'), 'The scheduled monitor must not evaluate retired radar alerts.');
assertRetiredRadar(!is_file($root . '/app/WeatherMapRainfallNowcastService.php'), 'The retired ECMWF nowcast service must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-rainfall-nowcast.php'), 'The retired nowcast diagnostic cron must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/rainfall-nowcast-diagnostic.php'), 'The retired radar diagnostic endpoint must be deleted.');
assertRetiredRadar(!is_file($root . '/app/H60BRainAnalysisService.php'), 'The retired H60B radar analysis service must be deleted.');
assertRetiredRadar(!is_file($root . '/app/H60BRainIntelligence.php'), 'The retired H60B radar tracking helpers must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/h60b-rain-intelligence.php'), 'The retired H60B radar API must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-h60b.php'), 'The retired H60B radar refresh cron must be deleted.');
assertRetiredRadar(!is_file($root . '/.github/workflows/production-weather-map-radar-smoke.yml'), 'The obsolete Rain Radar production workflow must be removed.');
assertRetiredRadar(is_file($root . '/.github/workflows/production-satellite-view-smoke.yml'), 'The satellite-only production verification workflow must remain.');
assertRetiredRadar(!str_contains($productionWorkflow, 'h60b-rain-intelligence') && !str_contains($productionWorkflow, 'ECMWF IFS Rain Radar'), 'Production verification must no longer depend on the retired Rain Radar backend.');
assertRetiredRadar(!str_contains($admin, 'H60BRainIntelligence') && !str_contains($admin, 'h60b_rain_intelligence') && !str_contains($admin, 'h60bRefreshTitle') && !str_contains($admin, 'check-h60b.php'), 'Admin must not expose the deleted H60B Rain Radar refresh panel.');
assertRetiredRadar(str_contains($admin, 'Precipitation (satellite imagery)'), 'Admin must retain the independent satellite-image precipitation feed-health indicator.');
assertRetiredRadar(str_contains($admin, 'EUMETSAT WMS cloud mask (MSG)') &&
    str_contains($admin, 'Cloud mask and Natural Colour RGB timestamps must match; precipitation freshness is independent.') &&
    is_string($adminHealth) && str_contains($adminHealth, "latest['msg_fes:clm']") &&
    !str_contains($adminHealth, "latest['mtg_fci:clm']"),
    'Admin must report restored WMS cloud and independent rainfall freshness without stale FCI references.');
assertRetiredRadar(!str_contains($monitor, 'H60BRainAnalysisService') && !str_contains($monitor, 'h60bRefreshLock'), 'The general monitor must not refresh retired H60B radar snapshots.');
$prefetch = file_get_contents($root . '/cron/prefetch-eumetsat-observations.php');
assertRetiredRadar(is_string($prefetch) &&
    str_contains($prefetch, 'EumetsatRainfallTileRenderer::recolourPng($rawPng)') &&
    str_contains($prefetch, '\'layers\' => $layer') &&
    str_contains($prefetch, '\'time\' => $variable === \'precipitation\' ? $rainObservationTime : $time') &&
    !str_contains($prefetch, 'H60BNativeGrid'),
    'Satellite precipitation must use the restored independent WMS image-tile path, not the removed H60B NetCDF reader.');

assertRetiredRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'Satellite precipitation must retain its independent map control.');
assertRetiredRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'Lightning must retain its independent map control.');
assertRetiredRadar(str_contains($weatherMapJs, 'ensureLightningTopmost();'), 'Lightning must remain independently layered above raster overlays.');

echo "Retired Rain Radar removal and Satellite View preservation checks passed." . PHP_EOL;
