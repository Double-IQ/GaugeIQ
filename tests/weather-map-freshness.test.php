<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
if (!is_string($source)) {
    throw new RuntimeException('Could not read weather-map client source.');
}
if (!str_contains($source, 'observationAgeMs >= 2 * 60 * 60 * 1000')) {
    throw new RuntimeException('Satellite status must change to DELAY only once the newest observation reaches the two-hour freshness threshold.');
}
if (!str_contains($source, 'latestFrameTimestamp + (2 * 60 * 60 * 1000) - Date.now()')) {
    throw new RuntimeException('Paused playback must schedule the same two-hour freshness transition.');
}
if (str_contains($source, 'observationAgeMs >= 45 * 60 * 1000') ||
    str_contains($source, 'latestFrameTimestamp + (45 * 60 * 1000) - Date.now()')) {
    throw new RuntimeException('The old 45-minute satellite status threshold must not remain.');
}
echo "Satellite observation freshness tests passed.\n";
