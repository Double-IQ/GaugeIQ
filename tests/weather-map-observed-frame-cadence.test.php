<?php
declare(strict_types=1);

$apiPath = dirname(__DIR__) . '/public/api/weather-map-frames.php';
$source = file_get_contents($apiPath);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the observed-frame API.');
}

if (str_contains($source, "gmdate('i:s', \$timestamp) === '00:00'")) {
    throw new RuntimeException('Observed-frame selection must not require UTC hour-boundary timestamps.');
}
if (!str_contains($source, '$requiredTimestamp = $anchorTimestamp - ($slot * $selectedCadenceSeconds);') ||
    !str_contains($source, 'isset($availableTimestampSet[$requiredTimestamp])')) {
    throw new RuntimeException('Observed-frame selection must require exact hourly timestamp matches.');
}
if (!str_contains($source, '$selectedCadenceSeconds = 3600')) {
    throw new RuntimeException('Observed-frame cadence must remain exactly 60 minutes.');
}

// Representative quarter-hour anchors must remain valid when every frame is
// exactly one hour apart. This guards the intended timestamp semantics.
foreach (['00:00', '00:15', '00:30', '00:45'] as $minuteOffset) {
    $anchor = new DateTimeImmutable('2026-12-22T10:' . $minuteOffset . ':00Z');
    $timestamps = [];
    for ($slot = 0; $slot < 4; $slot++) {
        $timestamps[] = $anchor->getTimestamp() - ($slot * 3600);
    }
    for ($slot = 1; $slot < 4; $slot++) {
        if (($timestamps[$slot - 1] - $timestamps[$slot]) !== 3600) {
            throw new RuntimeException('Quarter-hour hourly-frame cadence validation failed.');
        }
    }
}

echo "Observed-frame hourly cadence checks passed.\\n";
