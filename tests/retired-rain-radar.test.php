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
assertRetiredRadar(!str_contains($monitor, 'WeatherMapRainfallNowcastService') && !str_contains($monitor, 'evaluateEcmwfRainfallOutlookAlert'), 'The scheduled monitor must not refresh or alert on the retired ECMWF Rain Radar.');
assertRetiredRadar(!str_contains($weatherMapCache, 'FUTURE_FRAME_COUNT') && !str_contains($weatherMapCache, 'frame_type\' => \'future\''), 'The ECMWF map cache must schedule historical frames only, not Rain Radar forecast frames.');
assertRetiredRadar(!str_contains($productionSmoke, 'rainfallRadar') && !str_contains($productionSmoke, 'Rain Radar') && !str_contains($productionSmoke, 'radarData'), 'Production browser smoke tests must not depend on the retired Rain Radar.');
assertRetiredRadar(!str_contains($productionWorkflow, 'rainfallRadar') && !str_contains($productionWorkflow, 'Rain Radar') && !str_contains($productionWorkflow, 'radarData'), 'Production release workflow must verify Satellite View without requiring Rain Radar.');
assertRetiredRadar(!str_contains($phpWorkflow, 'ecmwf-only-rain-radar.test.php') && !str_contains($phpWorkflow, 'weather-map-rainfall-rate.test.php') && str_contains($phpWorkflow, 'tests/retired-rain-radar.test.php'), 'PHP CI must run the removal regression test, not retired Rain Radar tests.');
assertRetiredRadar(!str_contains($readme, 'rainfall-outlook') && !str_contains($readme, 'rainfall outlook') && !str_contains($readme, 'rainfall analysis'), 'README must not describe the retired rainfall-outlook feature.');

assertRetiredRadar(!is_file($root . '/app/WeatherMapRainfallNowcastService.php'), 'The retired ECMWF nowcast service must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-rainfall-nowcast.php'), 'The retired nowcast cron must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/rainfall-nowcast-diagnostic.php'), 'The retired radar diagnostic endpoint must be deleted.');
assertRetiredRadar(!is_file($root . '/public/rainfall-verification.php'), 'The retired rainfall verification page must be deleted.');
assertRetiredRadar(!is_file($root . '/.github/workflows/production-weather-map-radar-smoke.yml'), 'The radar-named production workflow must be replaced.');
assertRetiredRadar(!is_file($root . '/tests/ecmwf-only-rain-radar.test.php') && !is_file($root . '/tests/weather-map-rainfall-rate.test.php'), 'Radar-only tests must be deleted.');

assertRetiredRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'Satellite precipitation must retain its independent map control.');
assertRetiredRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'Observed lightning must retain its independent map control.');
assertRetiredRadar(str_contains($weatherMapJs, 'ensureLightningTopmost();'), 'Lightning must remain independently layered above raster overlays.');
assertRetiredRadar(str_contains($weatherMapJs, 'precipitationAvailable: item.precipitationAvailable === true'), 'Satellite frames must retain native precipitation availability metadata.');
assertRetiredRadar(str_contains($dashboard, 'weather-map-card-footer') && str_contains($dashboard, 'weather-map-compact-toggle'), 'Satellite View footer keeps its independent, non-radar class names.');

echo "Retired Rain Radar removal and Satellite View preservation checks passed.\n";
