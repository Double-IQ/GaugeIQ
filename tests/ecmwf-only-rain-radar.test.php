<?php
declare(strict_types=1);

function assertEcmwfOnlyRadar(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dashboard = file_get_contents(__DIR__ . '/../public/index.php');
$dashboardJs = file_get_contents(__DIR__ . '/../public/js/app.js');
$monitor = file_get_contents(__DIR__ . '/../cron/check-pressure.php');
$h60b = file_get_contents(__DIR__ . '/../app/H60BRainAnalysisService.php');
$observationTiles = file_get_contents(__DIR__ . '/../public/api/weather-map-observation-tile.php');

foreach (['RainfallPredictionService', 'RainConfirmationService', 'h60bRadarMotion',
    'h60bModelNowcast', 'COMBINED TWO-SOURCE', 'projected H60B', 'rain_confirmation'] as $legacy) {
    assertEcmwfOnlyRadar(!str_contains($dashboard, $legacy), "Dashboard still contains legacy radar logic: {$legacy}");
}
foreach (['rainfall-radar-card', 'GAUGEIQ RAIN RADAR', 'ECMWF RAINFALL FORECAST',
    'ECMWF IFS rainfall forecast only', 'rainfallRadarScanData', 'rainfallRadarScope'] as $retiredUi) {
    assertEcmwfOnlyRadar(!str_contains($dashboard, $retiredUi), "Obsolete standalone Rain Radar UI remains: {$retiredUi}");
}
foreach (['rainfallRadarScanData', 'rainfallRadarCompassButton', 'rainfallRadarEchoes', 'The primary Rain Radar', 'rain radar orientation'] as $retiredScript) {
    assertEcmwfOnlyRadar(!str_contains(strtolower($dashboardJs), strtolower($retiredScript)), "Obsolete Rain Radar JavaScript remains: {$retiredScript}");
}
assertEcmwfOnlyRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'The satellite precipitation map control must remain available.');
assertEcmwfOnlyRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'The independent lightning map control must remain available.');
assertEcmwfOnlyRadar(str_contains($monitor, 'WeatherMapRainfallNowcastService'), 'The scheduled ECMWF rainfall data refresh must remain available independently of the retired card.');
assertEcmwfOnlyRadar(!str_contains($monitor, 'RainConfirmationService'), 'The retired weighted confirmation engine must not run in the monitor cron.');
assertEcmwfOnlyRadar(str_contains($h60b, 'native_netcdf'), 'Native H60B observation processing must remain available.');
assertEcmwfOnlyRadar(str_contains($observationTiles, 'H60B') || str_contains($observationTiles, 'native'), 'Satellite observation tile processing must remain available.');

echo "ECMWF-only Rain Radar separation tests passed.\n";
