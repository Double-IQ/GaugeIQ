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
assertRainConfirmation($h60bOnly['evidence_score_percent'] === 20.0, 'A missing ECMWF and recorded source must not cause H60B to be renormalised to 100%.');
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
assertRainConfirmation($missing['evidence_score_percent'] === null, 'Missing evidence must not be assigned a zero score.');

echo "Weighted rain-confirmation tests passed.\n";
