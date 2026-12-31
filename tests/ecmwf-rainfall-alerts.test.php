<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/EcmwfRainfallAlertService.php';

function assertEcmwfRainAlert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = time();
$times = [
    gmdate('Y-m-d\\TH:00', $now + 3600),
    gmdate('Y-m-d\\TH:00', $now + 7200),
    gmdate('Y-m-d\\TH:00', $now + 10800),
];
$payload = [];
for ($i = 0; $i < 49; $i++) {
    $payload[] = ['hourly' => ['time' => $times, 'precipitation' => [0.0, 0.0, 0.0]]];
}

// Rain at the selected location should trigger inside every supported radius.
$payload[24]['hourly']['precipitation'][0] = 0.8;
$match = EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 15);
assertEcmwfRainAlert($match !== null, 'Rain at the selected location did not trigger an ECMWF alert.');
assertEcmwfRainAlert(abs((float)$match['precipitation_mm'] - 0.8) < 0.001, 'ECMWF alert rainfall amount was incorrect.');
assertEcmwfRainAlert((int)$match['lead_hours'] === 1, 'ECMWF alert lead time was incorrect.');

// The 0 km option must include only the selected centre point.
$payload[24]['hourly']['precipitation'][0] = 0.0;
$payload[25]['hourly']['precipitation'][0] = 1.2;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 0.0) === null,
    'Rain outside the selected location incorrectly triggered a 0 km alert.'
);
$firstRing = EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 33.4);
assertEcmwfRainAlert($firstRing !== null && $firstRing['distance_km'] > 30, 'Rain in the first 33.4 km grid ring did not trigger.');

// A second grid step (~66.7 km) is excluded from 33.4 km and included at 66.8 km.
$payload[25]['hourly']['precipitation'][0] = 0.0;
$payload[26]['hourly']['precipitation'][0] = 1.4;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 33.4) === null,
    'Rain in the second grid ring incorrectly triggered the 33.4 km alert.'
);
$secondRing = EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 66.8);
assertEcmwfRainAlert($secondRing !== null && $secondRing['distance_km'] > 60, 'Rain in the second 66.8 km grid ring did not trigger.');

// The display threshold is 0.2 mm; smaller traces must not alert.
$payload[25]['hourly']['precipitation'][0] = 0.19;
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 66.8) === null,
    'Sub-threshold precipitation incorrectly triggered an alert.'
);

// Only the next two hours are eligible; a third-hour-only event is ignored.
$payload[25]['hourly']['precipitation'] = [0.0, 0.0, 2.0];
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::findRainfall($payload, 0.0, 0.0, 66.8) === null,
    'Rain outside the two-hour alert window incorrectly triggered.'
);

$cooldownNow = time();
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::cooldownRemainingSeconds(gmdate('c', $cooldownNow - 3600), $cooldownNow) === 7200,
    'The three-hour ECMWF notification cooldown was not enforced.'
);
assertEcmwfRainAlert(
    EcmwfRainfallAlertService::cooldownRemainingSeconds(gmdate('c', $cooldownNow - 10800), $cooldownNow) === 0,
    'The ECMWF notification cooldown did not expire after three hours.'
);

$incompleteRejected = false;
try {
    EcmwfRainfallAlertService::findRainfall(array_slice($payload, 0, 10), 0.0, 0.0, 50);
} catch (RuntimeException) {
    $incompleteRejected = true;
}
assertEcmwfRainAlert($incompleteRejected, 'An incomplete ECMWF grid was accepted.');

$cron = file_get_contents(__DIR__ . '/../cron/check-pressure.php');
assertEcmwfRainAlert(is_string($cron), 'Could not read the scheduled monitor.');
assertEcmwfRainAlert(
    !str_contains($cron, "OR `key` LIKE 'ecmwf_rainfall_alert_%'"),
    'The hourly monitor still deletes ECMWF rainfall alert settings.'
);
assertEcmwfRainAlert(
    str_contains($cron, 'EcmwfRainfallAlertService') && str_contains($cron, 'evaluateLocation($locationId)'),
    'The hourly monitor is not wired to evaluate ECMWF rainfall alerts.'
);

echo "ECMWF rainfall alert tests passed.\n";
