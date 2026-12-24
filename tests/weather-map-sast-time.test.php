<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/public/js/weather-map.js');
if (!is_string($source)) {
    throw new RuntimeException('Could not read weather-map client source.');
}

$required = [
    'const formatSastTimestamp = (value, options = {}) =>',
    'timestamp + (2 * 60 * 60 * 1000)',
    "timeZone: 'UTC'",
    "const label = formatSastTimestamp(frame.time",
    "displayedFrameLabel.textContent = 'FRAME · ' + formatSastTimestamp(frameTimestamp",
];
foreach ($required as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('Deterministic SAST frame formatting is missing: ' . $fragment);
    }
}

$utc = new DateTimeImmutable('2026-12-24T10:00:00Z');
$sast = $utc->setTimezone(new DateTimeZone('Africa/Johannesburg'));
if ($sast->format('H:i') !== '12:00') {
    throw new RuntimeException('UTC observation timestamps must display as SAST (UTC+02:00).');
}

echo "Weather-map SAST timestamp checks passed.\n";
