<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BRainIntelligence.php';

function assertH60BRain(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$healthNow = strtotime('2026-12-19T05:00:00Z');
$healthCases = [
    ['2026-12-19T04:30:00Z', 'online'],
    ['2026-12-19T04:14:00Z', 'delayed'],
    ['2026-12-19T03:30:00Z', 'delayed'],
    ['2026-12-19T03:29:00Z', 'stale'],
    ['2026-12-19T02:00:00Z', 'stale'],
    ['2026-12-19T01:59:00Z', 'offline'],
    ['not-a-timestamp', 'offline'],
    ['2026-12-19T05:16:00Z', 'offline'],
];
foreach ($healthCases as [$validAt, $expectedStatus]) {
    $health = H60BRainIntelligence::observationHealth($validAt, $healthNow);
    assertH60BRain($health['status'] === $expectedStatus, 'H60B observation health was incorrect for ' . $validAt . '.');
}

$paletteCases = [
    [[199, 233, 180], 'moderate'],
    [[127, 205, 187], 'heavy'],
    [[65, 182, 196], 'very_heavy'],
    [[8, 29, 88], 'extreme'],
];
foreach ($paletteCases as [$rgb, $expected]) {
    $actual = H60BRainIntelligence::classifySourcePixel($rgb[0], $rgb[1], $rgb[2]);
    assertH60BRain($actual === $expected, 'H60B source palette category did not match ' . $expected . '.');
}
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(255, 255, 204) === null,
    'The zero-rate H60B palette colour must not be classified as rain.'
);
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(250, 253, 202) === null,
    'Estimated precipitation below 0.2 mm/h must be ignored.'
);
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(249, 253, 202) === 'light',
    'Estimated precipitation at or above 0.2 mm/h must be retained as light rain.'
);
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(255, 255, 255) === null,
    'Opaque white background pixels must not be mistaken for H60B rainfall.'
);
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(0, 0, 0) === null,
    'Opaque black background pixels must not be mistaken for H60B rainfall.'
);

assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(255, 255, 204, 127) === null,
    'Transparent H60B pixels must not be classified as precipitation.'
);

$eastLondon = H60BRainIntelligence::tilePixelToCoordinates(2, 2, 2, 512, 512, 1024, 1024);
assertH60BRain($eastLondon['longitude'] > 0.0 && $eastLondon['longitude'] < 90.0, 'XYZ pixel longitude is outside its expected tile.');
assertH60BRain($eastLondon['latitude'] > -66.6 && $eastLondon['latitude'] < 0.0, 'XYZ pixel latitude is outside its expected tile.');

$distance = H60BRainIntelligence::distanceKm(-32.9870, 27.9325, -32.9870, 28.9325);
assertH60BRain($distance > 90.0 && $distance < 100.0, 'WGS84 distance calculation is outside expected tolerance.');
$bearing = H60BRainIntelligence::bearingDegrees(-32.9870, 27.9325, -32.9870, 28.9325);
assertH60BRain(abs($bearing - 90.0) < 0.5, 'Eastward bearing calculation is incorrect.');

$invalidPixelRejected = false;
try {
    H60BRainIntelligence::classifySourcePixel(256, 0, 0);
} catch (InvalidArgumentException) {
    $invalidPixelRejected = true;
}
assertH60BRain($invalidPixelRejected, 'Out-of-range pixel channels must be rejected.');


$footprint = H60BRainIntelligence::summariseWetPixels([
    ['latitude' => -32.9870, 'longitude' => 27.0000, 'intensity' => 'heavy'],
    ['latitude' => -32.9900, 'longitude' => 27.0200, 'intensity' => 'very_heavy'],
    ['latitude' => -32.9870, 'longitude' => 29.5000, 'intensity' => 'extreme'],
    ['latitude' => -32.9870, 'longitude' => 27.1000, 'intensity' => 'clear'],
], -32.9870, 27.9325);
assertH60BRain(is_array($footprint), 'A valid nearby H60B footprint was not summarised.');
assertH60BRain($footprint['pixel_count'] === 2, 'The nearest footprint cluster included unrelated or non-rain pixels.');
assertH60BRain(in_array($footprint['dominant_intensity'], ['heavy', 'very_heavy'], true), 'The footprint lost its categorical intensity.');
assertH60BRain($footprint['nearest_intensity'] === 'very_heavy', 'The nearest observed pixel intensity was not retained.');

$trackedFrames = [];
foreach ([26.0, 26.5, 27.0, 27.3] as $index => $longitude) {
    $trackedFrames[] = [
        'time' => sprintf('2026-12-16T%02d:00:00Z', 10 + $index),
        'footprint' => [
            'centroid_latitude' => -32.9870,
            'centroid_longitude' => $longitude,
        ],
    ];
}
$motion = H60BRainIntelligence::trackFrames($trackedFrames, -32.9870, 27.9325);
assertH60BRain($motion['status'] === 'approaching', 'A consistent eastward rain footprint should be identified as approaching.');
assertH60BRain($motion['confidence'] === 'high', 'Four consistent observed frames should produce high motion confidence.');
assertH60BRain(is_int($motion['arrival_minutes']) && $motion['arrival_minutes'] > 0, 'A plausible approach should produce an arrival window.');

$insufficientMotion = H60BRainIntelligence::trackFrames([
    ['time' => '2026-12-16T10:00:00Z', 'footprint' => ['centroid_latitude' => -32.9870, 'centroid_longitude' => 27.0]],
], -32.9870, 27.9325);
assertH60BRain($insufficientMotion['arrival_minutes'] === null, 'A single observation must never produce an arrival estimate.');


$recedingFrames = [];
foreach ([28.0, 28.5, 29.0, 29.5] as $index => $longitude) {
    $recedingFrames[] = [
        'time' => sprintf('2026-12-16T%02d:00:00Z', 10 + $index),
        'footprint' => [
            'centroid_latitude' => -32.9870,
            'centroid_longitude' => $longitude,
        ],
    ];
}
$recedingMotion = H60BRainIntelligence::trackFrames($recedingFrames, -32.9870, 27.9325);
assertH60BRain($recedingMotion['closing_speed_kmh'] < 0.0, 'Rain moving away from the target must have a negative closing speed.');
assertH60BRain($recedingMotion['arrival_minutes'] === null, 'Rain moving away must never produce an arrival estimate.');

$staleGapMotion = H60BRainIntelligence::trackFrames([
    ['time' => '2026-12-16T10:00:00Z', 'footprint' => ['centroid_latitude' => -32.9870, 'centroid_longitude' => 26.0]],
    ['time' => '2026-12-16T12:00:00Z', 'footprint' => ['centroid_latitude' => -32.9870, 'centroid_longitude' => 27.0]],
], -32.9870, 27.9325);
assertH60BRain($staleGapMotion['arrival_minutes'] === null, 'A stale observation gap must not produce an arrival estimate.');

echo "H60B Rain Intelligence foundation tests passed.\n";
