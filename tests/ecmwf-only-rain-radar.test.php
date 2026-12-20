<?php
declare(strict_types=1);

function assertLegacyRadarRemoved(bool $condition, string $message): void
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

foreach ([
    'GAUGEIQ RAIN RADAR',
    'ECMWF RAINFALL FORECAST',
    'ECMWF IFS rainfall forecast only',
    'rainfallRadarScanData',
    'rainfallRadarCompassButton',
    'rainfallRadarScanButton',
    'rainfallRadarRangeButton',
    'radarFeedHealthy',
    'radarFeedStatusLabel',
    'rainfall-radar-card',
] as $legacy) {
    assertLegacyRadarRemoved(!str_contains($dashboard, $legacy), "Dashboard still renders obsolete Rain Radar UI: {$legacy}");
}
foreach ([
    'rainfallRadarScanData',
    'rainfallRadarCompassButton',
    'rainfallRadarEchoes',
    'gaugeiq-rain-radar-compass-enabled-v1',
    'rain radar orientation',
    'The primary Rain Radar',
] as $legacy) {
    assertLegacyRadarRemoved(!str_contains(strtolower($dashboardJs), strtolower($legacy)), "Dashboard JavaScript still contains obsolete Rain Radar behaviour: {$legacy}");
}
assertLegacyRadarRemoved(str_contains($monitor, 'WeatherMapRainfallNowcastService'), 'The scheduled ECMWF forecast guidance refresh remains available.');
assertLegacyRadarRemoved(str_contains($h60b, 'native_netcdf'), 'Native H60B observation processing remains available.');
assertLegacyRadarRemoved(str_contains($observationTiles, 'H60B') || str_contains($observationTiles, 'native'), 'Satellite precipitation tile processing remains available.');
assertLegacyRadarRemoved(str_contains($dashboard, 'weatherMapPrecipitationToggle') && str_contains($dashboard, 'weatherMapLightningToggle'), 'Satellite precipitation and lightning map controls remain in the dashboard.');

echo "Obsolete standalone Rain Radar removal tests passed.\n";
