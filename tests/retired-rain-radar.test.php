<?php
declare(strict_types=1);

function assertRetiredRadar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = dirname(__DIR__);
$dashboard = file_get_contents($root . '/public/index.php');
$dashboardJs = file_get_contents($root . '/public/js/app.js');
$dashboardCss = file_get_contents($root . '/public/css/app.css');
$monitor = file_get_contents($root . '/cron/check-pressure.php');
$admin = file_get_contents($root . '/public/admin.php');
$weatherMapJs = file_get_contents($root . '/public/js/weather-map.js');
$weatherMapCache = file_get_contents($root . '/app/WeatherMapCacheService.php');
$productionSmoke = file_get_contents($root . '/tests/production-weather-smoke.mjs');
$productionWorkflow = file_get_contents($root . '/.github/workflows/production-satellite-view-smoke.yml');
$phpWorkflow = file_get_contents($root . '/.github/workflows/php-lint.yml');
$readme = file_get_contents($root . '/README.md');

assertRetiredRadar(!str_contains($dashboard, 'rainfallRadar') && !str_contains($dashboard, 'rainfall-radar'), 'The dashboard must not render the retired Rain Radar card or its controls.');
assertRetiredRadar(!str_contains($dashboardJs, 'rainfallRadar'), 'Dashboard JavaScript must not initialise the retired Rain Radar renderer.');
assertRetiredRadar(!str_contains($dashboardCss, 'rainfall-radar') && !str_contains($dashboardCss, 'rainfall-nowcast-card'), 'Dashboard CSS must not retain retired radar or nowcast card styles.');
assertRetiredRadar(!str_contains($admin, 'rainfall-verification.php'), 'Admin must not link to the deleted rainfall verification page.');
assertRetiredRadar(!str_contains($admin, 'H60BRainIntelligence') && !str_contains($admin, 'h60b_rain_intelligence') && !str_contains($admin, 'h60bRefreshTitle') && !str_contains($admin, 'check-h60b.php'), 'Admin must not expose the retired H60B Rain Radar snapshot refresh panel.');
assertRetiredRadar(str_contains($admin, 'Precipitation (H60B)'), 'Admin must retain the independent EUMETSAT Satellite View precipitation feed-health indicator.');
assertRetiredRadar(!str_contains($monitor, 'WeatherMapRainfallNowcastService') && !str_contains($monitor, 'evaluateEcmwfRainfallOutlookAlert'), 'The scheduled monitor must not refresh or alert on the retired ECMWF Rain Radar.');
assertRetiredRadar(!str_contains($weatherMapCache, 'FUTURE_FRAME_COUNT') && !str_contains($weatherMapCache, 'frame_type\' => \'future\''), 'The ECMWF map cache must schedule historical frames only, not Rain Radar forecast frames.');
assertRetiredRadar(!str_contains($productionSmoke, 'ECMWF IFS Rain Radar') && !str_contains($productionSmoke, 'h60b-rain-intelligence') && !str_contains($productionSmoke, 'rainfallRadarEchoes') && !str_contains($productionSmoke, 'radarData'), 'Production browser smoke tests must not depend on the retired Rain Radar backend.');
assertRetiredRadar(!str_contains($productionWorkflow, 'h60b-rain-intelligence') && !str_contains($productionWorkflow, 'ECMWF IFS Rain Radar') && !str_contains($productionWorkflow, 'radarData'), 'Production release workflow must verify Satellite View without requiring Rain Radar.');
assertRetiredRadar(!str_contains($phpWorkflow, 'ecmwf-only-rain-radar.test.php') && !str_contains($phpWorkflow, 'weather-map-rainfall-rate.test.php') && str_contains($phpWorkflow, 'tests/retired-rain-radar.test.php'), 'PHP CI must run the removal regression test, not retired Rain Radar tests.');
assertRetiredRadar(!str_contains($readme, 'rainfall-outlook') && !str_contains($readme, 'rainfall outlook') && !str_contains($readme, 'rainfall analysis'), 'README must not describe the retired rainfall-outlook feature.');

assertRetiredRadar(!is_file($root . '/app/WeatherMapRainfallNowcastService.php'), 'The retired ECMWF nowcast service must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-rainfall-nowcast.php'), 'The retired nowcast cron must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/rainfall-nowcast-diagnostic.php'), 'The retired radar diagnostic endpoint must be deleted.');
assertRetiredRadar(!is_file($root . '/public/rainfall-verification.php'), 'The retired rainfall verification page must be deleted.');
assertRetiredRadar(!is_file($root . '/.github/workflows/production-weather-map-radar-smoke.yml'), 'The radar-named production workflow must be replaced.');
assertRetiredRadar(!is_file($root . '/tests/ecmwf-only-rain-radar.test.php') && !is_file($root . '/tests/weather-map-rainfall-rate.test.php'), 'Radar-only tests must be deleted.');
assertRetiredRadar(!is_file($root . '/app/H60BRainAnalysisService.php') && !is_file($root . '/app/H60BRainIntelligence.php'), 'The unused H60B Rain Radar tracking engine and motion helpers must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/h60b-rain-intelligence.php'), 'The unused H60B Rain Radar API must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-h60b.php') && !is_file($root . '/docs/h60b-refresh-cron.md'), 'The dedicated Rain Radar refresh cron and its setup instructions must be deleted.');
assertRetiredRadar(!is_file($root . '/tests/h60b-rain-intelligence.test.php'), 'The retired H60B Rain Intelligence tests must be deleted.');
assertRetiredRadar(!str_contains($monitor, 'H60BRainAnalysisService') && !str_contains($monitor, 'h60bRefreshLock'), 'The general monitor must not refresh H60B Rain Radar tracking snapshots.');
$nativeGrid = file_get_contents($root . '/app/H60BNativeGrid.php');
assertRetiredRadar(!str_contains($nativeGrid, 'nearestWetPixels') && !str_contains($nativeGrid, 'radar_pixels') && !str_contains($nativeGrid, 'H60BRainIntelligence'), 'The native H60B reader must retain only Satellite View tile rendering.');
assertRetiredRadar(!str_contains($productionWorkflow, 'h60b-rain-intelligence'), 'Production Satellite View verification must not call the retired Rain Intelligence API.');

assertRetiredRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'Satellite precipitation must retain its independent map control.');
assertRetiredRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'Observed lightning must retain its independent map control.');
assertRetiredRadar(str_contains($weatherMapJs, 'ensureLightningTopmost();'), 'Lightning must remain independently layered above raster overlays.');
assertRetiredRadar(str_contains($weatherMapJs, 'precipitationAvailable: item.precipitationAvailable === true'), 'Satellite frames must retain native precipitation availability metadata.');
assertRetiredRadar(str_contains($dashboard, 'weather-map-card-footer') && str_contains($dashboard, 'weather-map-compact-toggle'), 'Satellite View footer keeps its independent, non-radar class names.');

echo "Retired Rain Radar removal and Satellite View preservation checks passed.\n";
