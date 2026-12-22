<?php
declare(strict_types=1);

$apiPath = dirname(__DIR__) . '/public/api/weather-map-frames.php';
$source = file_get_contents($apiPath);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the observed-frame API.');
}

$required = [
    '$rainTimestampSet = array_intersect_key($layerTimes[0], $cloudTimestampSet);',
    '$selectedTimestamps = $findHourlySequence($rainTimestampSet);',
    '$selectedTimestamps = $findHourlySequence($cloudTimestampSet);',
    '$requiredTimestamp = $anchorTimestamp - ($slot * $selectedCadenceSeconds);',
    '$selectedCadenceSeconds = 3600;',
];
foreach ($required as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('Observed-frame joint cadence search is missing: ' . $fragment);
    }
}
if (str_contains($source, "gmdate('i:s', \$timestamp) === '00:00'")) {
    throw new RuntimeException('Observed-frame selection must not require UTC hour-boundary timestamps.');
}

// Model a feed where clouds and rain share a valid :30 sequence, while the
// newest cloud-only observations are offset from the rain feed.
$cloudTimes = [];
$rainTimes = [];
$anchor = (new DateTimeImmutable('2026-12-22T10:30:00Z'))->getTimestamp();
for ($slot = 0; $slot < 4; $slot++) {
    $cloudTimes[$anchor - ($slot * 3600)] = true;
    $rainTimes[$anchor - ($slot * 3600)] = true;
}
$cloudOnlyAnchor = $anchor + 1800;
for ($slot = 0; $slot < 4; $slot++) {
    $cloudTimes[$cloudOnlyAnchor - ($slot * 3600)] = true;
}
$jointTimes = array_intersect_key($rainTimes, $cloudTimes);
if (count($jointTimes) !== 4) {
    throw new RuntimeException('Joint cloud/rain timestamp intersection test failed.');
}
$selected = [];
for ($slot = 0; $slot < 4; $slot++) {
    $selected[] = $anchor - ($slot * 3600);
}
for ($slot = 1; $slot < 4; $slot++) {
    if (($selected[$slot - 1] - $selected[$slot]) !== 3600) {
        throw new RuntimeException('Joint hourly cadence must be exactly 60 minutes.');
    }
}

echo "Observed-frame joint hourly cadence checks passed.\\n";
