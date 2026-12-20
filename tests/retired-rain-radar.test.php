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
$weatherMapJs = file_get_contents($root . '/public/js/weather-map.js');

assertRetiredRadar(!str_contains($dashboard, 'rainfallRadar') && !str_contains($dashboard, 'rainfall-radar'), 'No Rain Radar markup or PHP rendering must remain on the dashboard.');
assertRetiredRadar(!str_contains($dashboard, 'rainfallRadarScanData'), 'The dashboard must not embed retired radar forecast data.');
assertRetiredRadar(!str_contains($dashboardJs, 'rainfallRadar'), 'The dashboard JavaScript must not initialise retired radar controls or rendering.');
assertRetiredRadar(!str_contains($dashboardCss, 'rainfall-radar') && !str_contains($dashboardCss, 'rainfall-nowcast-card'), 'The dashboard stylesheet must not retain retired radar or nowcast card styles.');
assertRetiredRadar(!str_contains($admin, 'rainfall-verification.php'), 'Admin must not link to the deleted rainfall verification page.');
assertRetiredRadar(!str_contains($dashboardCss, 'radar-card-footer') && !str_contains($dashboardCss, 'radar-compact-toggle'), 'Satellite footer styles must not depend on retired radar class names.');
assertRetiredRadar(str_contains($dashboard, 'weather-map-card-footer') && str_contains($dashboard, 'weather-map-compact-toggle'), 'Satellite footer retains its renamed independent map styling.');
assertRetiredRadar(!str_contains($monitor, 'WeatherMapRainfallNowcastService'), 'The scheduled monitor must not refresh the retired ECMWF radar.');
assertRetiredRadar(!str_contains($monitor, 'evaluateEcmwfRainfallOutlookAlert'), 'The scheduled monitor must not evaluate retired radar alerts.');
assertRetiredRadar(!is_file($root . '/app/WeatherMapRainfallNowcastService.php'), 'The retired ECMWF nowcast service must be deleted.');
assertRetiredRadar(!is_file($root . '/cron/check-rainfall-nowcast.php'), 'The retired nowcast diagnostic cron must be deleted.');
assertRetiredRadar(!is_file($root . '/public/api/rainfall-nowcast-diagnostic.php'), 'The retired radar diagnostic endpoint must be deleted.');

assertRetiredRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'Satellite precipitation must retain its independent map control.');
assertRetiredRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'Lightning must retain its independent map control.');
assertRetiredRadar(str_contains($weatherMapJs, 'ensureLightningTopmost();'), 'Lightning must remain independently layered above raster overlays.');

echo "Retired Rain Radar removal and Satellite View preservation checks passed.\\n";
