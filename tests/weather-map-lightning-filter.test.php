<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/WeatherMapRegionSettings.php';
require_once __DIR__ . '/../app/WeatherMapLightningFilter.php';

$now = new DateTimeImmutable('2026-12-19T06:00:00Z');
$stamp = static fn(int $offsetSeconds): string => $now->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds')->format('Y-m-d\TH:i:s\Z');
$bounds = [20.0, -40.0, 35.0, -25.0];

foreach ([
    -121 => false,
    -120 => true,
    0 => true,
    1200 => true,
    1800 => true,
    3600 => true,
    3601 => false,
] as $ageSeconds => $expectedFresh) {
    if (WeatherMapLightningFilter::isFreshCoverageAge((int)$ageSeconds) !== $expectedFresh) {
        throw new RuntimeException('Lightning feed freshness window mismatch at ' . $ageSeconds . ' seconds.');
    }
}

$items = [
    ['id' => 'inside', 'time' => $stamp(-120), 'latitude' => -32.0, 'longitude' => 27.0],
    ['id' => 'edge-buffer', 'time' => $stamp(-180), 'latitude' => -32.0, 'longitude' => 19.7],
    ['id' => 'outside-buffer', 'time' => $stamp(-180), 'latitude' => -32.0, 'longitude' => 19.0],
    ['id' => 'stale', 'time' => $stamp(-3661), 'latitude' => -32.0, 'longitude' => 27.0],
    ['id' => 'one-hour-edge', 'time' => $stamp(-3600), 'latitude' => -32.0, 'longitude' => 27.0],
    ['id' => 'future-allowed', 'time' => $stamp(30), 'latitude' => -32.0, 'longitude' => 27.0],
    ['id' => 'future-rejected', 'time' => $stamp(61), 'latitude' => -32.0, 'longitude' => 27.0],
    ['id' => 'wrong-region', 'time' => $stamp(-60), 'latitude' => -10.0, 'longitude' => 27.0],
    ['id' => 'invalid-coordinate', 'time' => $stamp(-60), 'latitude' => 'NaN', 'longitude' => 27.0],
    ['id' => 'missing-time', 'latitude' => -32.0, 'longitude' => 27.0],
];

$filtered = WeatherMapLightningFilter::filter($items, $bounds, $now);
$ids = array_column($filtered, 'id');
sort($ids);
$expected = ['edge-buffer', 'future-allowed', 'inside', 'one-hour-edge'];
sort($expected);
if ($ids !== $expected) {
    throw new RuntimeException('Selected-region lightning filtering failed: ' . json_encode($ids));
}

$expanded = WeatherMapLightningFilter::expandedBounds($bounds);
if (!($expanded[0] < $bounds[0] && $expanded[1] < $bounds[1] &&
    $expanded[2] > $bounds[2] && $expanded[3] > $bounds[3])) {
    throw new RuntimeException('The 50 km lightning edge buffer was not applied.');
}

echo "Weather-map lightning region and age filter tests passed.\n";
