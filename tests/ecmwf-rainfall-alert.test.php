<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/EcmwfRainfallAlertService.php';

function assertEcmwfRainAlert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$latitude = -32.986955;
$longitude = 27.932527;
$grid = EcmwfRainfallAlertService::buildGrid($latitude, $longitude);
assertEcmwfRainAlert(count($grid) === 49, 'The alert must use the same 7 × 7 ECMWF grid as the radar card.');
assertEcmwfRainAlert(abs($grid[24]['latitude'] - $latitude) < 0.000001, 'The grid centre latitude must equal the selected GaugeIQ location.');
assertEcmwfRainAlert(abs($grid[24]['longitude'] - $longitude) < 0.000001, 'The grid centre longitude must equal the selected GaugeIQ location.');
assertEcmwfRainAlert(EcmwfRainfallAlertService::distanceKm($latitude, $longitude, $latitude, $longitude) < 0.001, 'The selected location must have zero distance from itself.');

$now = new DateTimeImmutable('2026-12-28T20:10:00Z');
$times = ['2026-12-28T20:00', '2026-12-28T21:00', '2026-12-28T22:00', '2026-12-28T23:00'];
$points = [];
for ($i = 0; $i < 49; $i++) {
    $points[] = ['hourly' => ['time' => $times, 'precipitation' => [0.0, 0.0, 0.0, 0.0]]];
}

// A neighbouring grid point is about 33 km away: outside 15 km but inside 50 km.
$points[17]['hourly']['precipitation'][1] = 0.6;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfallMatch($points, $grid, $latitude, $longitude, 15, $now) === null,
    'Rain outside the selected radius must not trigger an alert.'
);
$nearby = EcmwfRainfallAlertService::findRainfallMatch($points, $grid, $latitude, $longitude, 50, $now);
assertEcmwfRainAlert($nearby !== null && abs($nearby['precipitation'] - 0.6) < 0.001, 'Rain inside the selected radius must be detected.');
assertEcmwfRainAlert($nearby['time']->format('Y-m-d H:i') === '2026-12-28 21:00', 'The alert must identify the forecast hour.');
$points[17]['hourly']['precipitation'][0] = 1.0;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfallMatch($points, $grid, $latitude, $longitude, 50, $now)['time']->format('H:i') === '21:00',
    'An already-started forecast hour must not trigger a future rainfall alert.'
);

$points[17]['hourly']['precipitation'][1] = 0.19;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfallMatch($points, $grid, $latitude, $longitude, 50, $now) === null,
    'Rain below the radar display threshold of 0.2 mm/h must not trigger an alert.'
);
$points[17]['hourly']['precipitation'][1] = 0.6;
$points[17]['hourly']['time'] = ['2026-12-28T23:00', '2026-12-29T00:00', '2026-12-29T01:00', '2026-12-29T02:00'];
$points[17]['hourly']['precipitation'] = [0.6, 0.6, 0.6, 0.6];
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfallMatch($points, $grid, $latitude, $longitude, 50, $now) === null,
    'Forecast rain beyond the next two-hour alert window must be ignored.'
);

$monitor = file_get_contents(__DIR__ . '/../cron/check-pressure.php');
assertEcmwfRainAlert(is_string($monitor) && str_contains($monitor, 'EcmwfRainfallAlertService'), 'The hourly monitor must load the ECMWF rainfall alert service.');
assertEcmwfRainAlert(!str_contains($monitor, "OR `key` LIKE 'ecmwf_rainfall_alert_%'"), 'The monitor cleanup must preserve ECMWF rainfall alert settings.');
assertEcmwfRainAlert(str_contains($monitor, '->evaluate()'), 'The hourly monitor must evaluate ECMWF rainfall alerts.');
$alertCall = strpos($monitor, '// ECMWF rainfall outlook notifications');
$weatherFetch = strpos($monitor, '$current = $service->fetchCurrent();');
assertEcmwfRainAlert($alertCall !== false && $weatherFetch !== false && $alertCall < $weatherFetch, 'ECMWF alerts must still run if the separate standard weather fetch fails.');

echo 'ECMWF rainfall alert tests passed.' . PHP_EOL;
