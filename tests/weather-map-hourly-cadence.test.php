<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../public/api/weather-map-frames.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read weather-map frame source.');
}

if (!str_contains($source, '$maximumOffsetSeconds = 30 * 60;')) {
    throw new RuntimeException('Hourly observation slots must allow up to 30 minutes of source cadence drift.');
}
if (!str_contains($source, '$selectedCadenceSeconds = 3600;')) {
    throw new RuntimeException('Satellite observations must use one-hour windows.');
}
if (!str_contains($source, '$selectedCadenceLabel = \'approximately-hourly-fallback\';')) {
    throw new RuntimeException('The published cadence must be identified as hourly.');
}
if (str_contains($source, '$selectedTimestamps = $selectCadence(1800, 4);')) {
    throw new RuntimeException('The publisher must not prefer 30-minute observation windows.');
}
if (!str_contains($source, 'Four synchronised hourly observations are not available')) {
    throw new RuntimeException('The publisher must report when four hourly observations cannot be selected.');
}

echo "Satellite hourly observation cadence tests passed.\n";
