<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/RainConfirmationService.php';

function assertRainConfirmation(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$now = strtotime('2026-12-17T10:00:00Z');
$weights = [
    'ecmwf' => ['score' => 100.0, 'rate_mm_per_hour' => 5.0],
    'recorded' => ['score' => 100.0, 'rate_mm_per_hour' => 5.0],
    'h60b' => ['score' => 100.0],
];
$allAgree = RainConfirmationService::evaluateEvidence(
    $weights['ecmwf'], $weights['recorded'], $weights['h60b'], $now
);
assertRainConfirmation($allAgree['status'] === 'strong_corroboration', 'All three wet sources should produce strong corroboration.');
assertRainConfirmation($allAgree['intensity'] === 'heavy', 'Heavy classification requires both ECMWF and recorded rainfall to support >=5 mm/h.');
assertRainConfirmation($allAgree['available_weight_percent'] === 100, 'All source weights should total 100%.');

$h60bOnly = RainConfirmationService::evaluateEvidence(
    null, null, ['score' => 100.0, 'intensity' => 'extreme'], $now
);
assertRainConfirmation($h60bOnly['status'] === 'satellite_signal_only', 'H60B alone must remain a satellite-only signal.');
assertRainConfirmation($h60bOnly['intensity'] === 'unconfirmed', 'H60B alone must never classify rain intensity.');
assertRainConfirmation($h60bOnly['weighted_score'] === 20.0, 'A missing ECMWF and recorded source must not cause H60B to be renormalised to 100%.');
assertRainConfirmation($h60bOnly['available_weight_percent'] === 20, 'H60B-only evidence must report only 20% source coverage.');

$ecmwfAndSatellite = RainConfirmationService::evaluateEvidence(
    ['score' => 100.0, 'rate_mm_per_hour' => 8.0],
    null,
    ['score' => 100.0],
    $now
);
assertRainConfirmation($ecmwfAndSatellite['status'] === 'possible_rain', 'ECMWF and H60B without recorded rainfall should remain a possible-rain signal, not confirmation.');
assertRainConfirmation($ecmwfAndSatellite['intensity'] === 'unconfirmed', 'Without recorded rainfall, high intensity must remain unconfirmed.');

$traceRecorded = RainConfirmationService::evaluateEvidence(
    ['score' => 0.0, 'rate_mm_per_hour' => 0.0],
    ['score' => 0.0, 'rate_mm_per_hour' => 0.04],
    ['score' => 0.0],
    $now
);
assertRainConfirmation($traceRecorded['status'] === 'no_rain_signal', 'Recorded rainfall below 0.2 mm/h must not be classified as rain.');

$lightRecorded = RainConfirmationService::evaluateEvidence(
    ['score' => 0.0, 'rate_mm_per_hour' => 0.0],
    ['score' => 4.0, 'rate_mm_per_hour' => 0.2],
    ['score' => 0.0],
    $now
);
assertRainConfirmation($lightRecorded['status'] === 'rain_recorded', 'The exact 0.2 mm/h threshold must count as recorded rain.');
assertRainConfirmation($lightRecorded['intensity'] === 'light', 'The threshold-level rain classification should remain light.');

$thresholdAgreement = RainConfirmationService::evaluateEvidence(
    ['score' => 4.0, 'rate_mm_per_hour' => 0.2],
    ['score' => 4.0, 'rate_mm_per_hour' => 0.2],
    ['score' => 20.0],
    $now
);
assertRainConfirmation($thresholdAgreement['status'] === 'strong_corroboration', 'Three sources agreeing at the 0.2 mm/h threshold should be strongly corroborated.');

$missing = RainConfirmationService::evaluateEvidence(null, null, null, $now);
assertRainConfirmation($missing['status'] === 'insufficient_evidence', 'Missing sources must not be treated as dry weather.');
assertRainConfirmation($missing['weighted_score'] === null, 'Missing evidence must not be assigned a zero score.');


 // Rendered WMS RGB snapshots must never enter the numeric H60B evidence slot.
$pdo = new PDO('sqlite::memory:');
$service = new RainConfirmationService($pdo);
$recordedMethod = new ReflectionMethod(RainConfirmationService::class, 'recordedEvidence');
$recordedMethod->setAccessible(true);
$recordedBelowThreshold = $recordedMethod->invoke($service, [
    ['rainfall_mm' => 0.1999, 'observed_at' => gmdate('c', $now)],
], $now);
assertRainConfirmation(is_array($recordedBelowThreshold), 'A recent recorded rainfall sample should be available for threshold testing.');
assertRainConfirmation(abs($recordedBelowThreshold['rate_mm_per_hour'] - 0.1999) < 0.000001, 'Recorded rainfall must retain its unrounded rate for threshold decisions.');
$recordedBelowAssessment = RainConfirmationService::evaluateEvidence(
    ['score' => 0.0, 'rate_mm_per_hour' => 0.0],
    $recordedBelowThreshold,
    ['score' => 0.0],
    $now
);
assertRainConfirmation($recordedBelowAssessment['status'] === 'no_rain_signal', 'A raw recorded rate of 0.1999 mm/h must remain below the wet threshold.');
$recordedAtThreshold = $recordedMethod->invoke($service, [
    ['rainfall_mm' => 0.2, 'observed_at' => gmdate('c', $now)],
], $now);
$recordedAtThresholdAssessment = RainConfirmationService::evaluateEvidence(
    ['score' => 0.0, 'rate_mm_per_hour' => 0.0],
    $recordedAtThreshold,
    ['score' => 0.0],
    $now
);
assertRainConfirmation($recordedAtThresholdAssessment['status'] === 'rain_recorded', 'A raw recorded rate of exactly 0.2 mm/h must count as rain.');

$h60bMethod = new ReflectionMethod(RainConfirmationService::class, 'h60bEvidence');
$h60bMethod->setAccessible(true);
$wmsOnly = $h60bMethod->invoke($service, [
    'numeric_rainfall_available' => false,
    'measurement_source' => 'wms_rendered_image',
    'frames' => [['time' => gmdate('c', $now), 'footprint' => ['nearest_distance_km' => 1.0]]],
], $now);
assertRainConfirmation($wmsOnly === null, 'WMS-rendered RGB data must be excluded from numeric rain confirmation.');

$native = $h60bMethod->invoke($service, [
    'numeric_rainfall_available' => true,
    'measurement_source' => 'native_netcdf',
    'native_observation' => [
        'valid_at' => gmdate('c', $now),
        'nearest_wet_pixel' => [
            'distance_km' => 1.84,
            'rainfall_mm_per_hour' => 6.6,
            'quality_index_percent' => 30.0,
        ],
    ],
], $now);
assertRainConfirmation(is_array($native), 'Native H60B rr/qind must be accepted as satellite evidence.');
assertRainConfirmation(abs($native['rainfall_rate_mm_per_hour'] - 6.6) < 0.01, 'Native H60B rainfall rate was not retained.');
assertRainConfirmation(abs($native['quality_index_percent'] - 30.0) < 0.01, 'Native H60B quality index was not retained.');
assertRainConfirmation($native['score'] >= 20.0, 'A strong nearby native rainfall measurement should support the fusion result.');

echo "Weighted rain-confirmation tests passed.\n";
