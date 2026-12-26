<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/ObservedRainfallMatcher.php';

function assertRainMatch(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$base = strtotime('2026-12-26T10:00:00Z');
$cloud = [$base + 3 * 3600, $base + 2 * 3600, $base + 3600, $base];
$rain = [$base + 3 * 3600 + 900, $base + 2 * 3600 - 600, $base + 3600 + 1800, $base - 1200];
$matches = ObservedRainfallMatcher::match($cloud, $rain, 3600);
assertRainMatch(count($matches) === 4, 'Each hourly cloud frame should find its nearest rainfall image within one hour.');
assertRainMatch($matches[$cloud[0]]['timestamp'] === $rain[0], 'Newest cloud frame should select its nearest later rainfall observation.');
assertRainMatch($matches[$cloud[1]]['timestamp'] === $rain[1], 'Second cloud frame should select its nearest earlier rainfall observation.');
assertRainMatch(count(array_unique(array_column($matches, 'timestamp'))) === count($matches), 'A rainfall observation must not be reused by multiple cloud frames.');

$outsideTolerance = ObservedRainfallMatcher::match([$base], [$base + 3601], 3600);
assertRainMatch($outsideTolerance === [], 'Rainfall more than one hour away must not be matched.');

$equalDistance = ObservedRainfallMatcher::match([$base], [$base - 900, $base + 900], 3600);
assertRainMatch($equalDistance[$base]['timestamp'] === $base + 900, 'Equal-distance matches should prefer the newer rainfall observation.');

$invalidRejected = false;
try {
    ObservedRainfallMatcher::match([$base], [-1]);
} catch (InvalidArgumentException) {
    $invalidRejected = true;
}
assertRainMatch($invalidRejected, 'Negative rainfall timestamps must be rejected.');

echo 'Independent cloud/rain timestamp matching tests passed.' . PHP_EOL;
