<?php
declare(strict_types=1);

function assertEcmwfOnlyRadar(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$dashboard = file_get_contents(__DIR__ . '/../public/index.php');
$dashboardJs = file_get_contents(__DIR__ . '/../public/js/app.js');
$weatherMapJs = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
$monitor = file_get_contents(__DIR__ . '/../cron/check-pressure.php');
$service = file_get_contents(__DIR__ . '/../app/WeatherMapRainfallNowcastService.php');

assertEcmwfOnlyRadar(str_contains($dashboard, 'rainfall-radar-card'), 'The Rain Radar card must remain in the dashboard.');
assertEcmwfOnlyRadar(str_contains($dashboard, 'GAUGEIQ RAIN RADAR'), 'The Rain Radar heading must remain visible.');
assertEcmwfOnlyRadar(str_contains($dashboard, 'ECMWF IFS rainfall forecast only'), 'The card must identify ECMWF IFS as its sole rainfall source.');
assertEcmwfOnlyRadar(str_contains($dashboard, 'weather_map_rainfall_nowcast'), 'The dashboard must read the scheduled ECMWF IFS rainfall payload.');
assertEcmwfOnlyRadar(str_contains($dashboardJs, 'ECMWF IFS Rain Radar'), 'The ECMWF IFS radar renderer must be present.');
assertEcmwfOnlyRadar(str_contains($dashboardJs, 'precipitation_mm_per_hour'), 'Radar echoes must use ECMWF IFS precipitation rates.');
$radarRendererStart = strpos($dashboardJs, '// ECMWF IFS Rain Radar');
$radarRenderer = $radarRendererStart === false ? '' : substr($dashboardJs, $radarRendererStart);
assertEcmwfOnlyRadar($radarRenderer !== '' && !str_contains($radarRenderer, 'windCompassEnabled'), 'Rain Radar compass must not be coupled to the Wind compass.');
assertEcmwfOnlyRadar(str_contains($service, "'source' => 'ECMWF IFS'"), 'Rainfall service must publish ECMWF IFS source data.');
assertEcmwfOnlyRadar(str_contains($service, 'ecmwf_ifs025'), 'Rainfall service must read the scheduled ECMWF IFS 0.25-degree feed.');
assertEcmwfOnlyRadar(str_contains($service, 'curl_init($url)'), 'Rainfall service must fetch ECMWF frames directly from the allow-listed upstream object.');
assertEcmwfOnlyRadar(str_contains($service, 'Direct ECMWF rainfall byte-range request failed'), 'Rainfall service must verify direct upstream byte-range responses.');
assertEcmwfOnlyRadar(!str_contains($service, 'weather-map-proxy.php') && !str_contains($service, 'proxyUrl('), 'Rain Radar refresh must not loop through the public GaugeIQ proxy.');
assertEcmwfOnlyRadar(str_contains($monitor, 'WeatherMapRainfallNowcastService'), 'Scheduled ECMWF IFS rainfall refresh must remain active.');
assertEcmwfOnlyRadar(!str_contains($monitor, 'RainConfirmationService'), 'The radar must not depend on blended rain-confirmation logic.');

assertEcmwfOnlyRadar(str_contains($dashboard, 'weatherMapPrecipitationToggle'), 'Satellite precipitation must retain its independent map control.');
assertEcmwfOnlyRadar(str_contains($dashboard, 'weatherMapLightningToggle'), 'Lightning must retain its independent map control.');
assertEcmwfOnlyRadar(str_contains($weatherMapJs, 'precipitationAvailable: item.precipitationAvailable === true'), 'Map frame metadata must preserve native precipitation availability.');
assertEcmwfOnlyRadar(str_contains($weatherMapJs, "frame.precipitationAvailable === true"), 'Unavailable precipitation frames must not request rainfall tiles.');
assertEcmwfOnlyRadar(str_contains($weatherMapJs, 'ensureLightningTopmost();'), 'Lightning must be raised above raster layers when enabled.');

echo "ECMWF IFS Rain Radar and independent weather-map overlay tests passed.\n";
