<?php
declare(strict_types=1);

$apiPath = dirname(__DIR__) . '/public/api/weather-map-frames.php';
$source = file_get_contents($apiPath);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the observed-frame API.');
}

$apiRequired = [
    '$findCadenceSequence = static function (array $timestampSet, int $cadenceSeconds): ?array {',
    '$selectedTimestamps = $findCadenceSequence($cloudTimestampSet, $selectedCadenceSeconds);',
    '$selectedCadenceSeconds = 3600;',
    '$selectedCadenceSeconds = 1800;',
    "$selectedCadenceLabel = 'approximately-30-minute';",
];
foreach ($apiRequired as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('Observed-frame cadence fallback is missing: ' . $fragment);
    }
}
$cronSource = file_get_contents(dirname(__DIR__) . '/cron/prefetch-eumetsat-observations.php');
if (!is_string($cronSource) ||
    !str_contains($cronSource, '$workerScheduleCadence') ||
    !str_contains($cronSource, 'in_array($intervalSeconds, [1800, 3600], true)')) {
    throw new RuntimeException('Prefetch workers must accept and preserve the selected 30- or 60-minute cadence.');
}
$rainRequired = [
    'ObservedFrameTimeline::select($rainServerTimelineTimes, $exactRainTimes)',
    'H60BNativeGridArchive::pathForObservation($cloudTime, $prefetchCacheRoot)',
    '$nativeGridObservationTimesByFrame[$cloudTime] = $validFingerprint ? $cloudTime : null;',
];
foreach ($rainRequired as $fragment) {
    if (!str_contains($cronSource, $fragment)) {
        throw new RuntimeException('Exact-match rolling H60B timeline selection is missing: ' . $fragment);
    }
}
if (str_contains($cronSource, 'foreach ([3600, 1800] as $rainCadenceSeconds)') ||
    str_contains($cronSource, '$nativeCandidatesByEpoch')) {
    throw new RuntimeException('H60B observations must never be paired using cadence substitution or a time tolerance.');
}
if (!str_contains($source, '$previousRequestedEpoch - $requestedEpoch !== 3600')) {
    throw new RuntimeException('The requested rolling cloud timeline must enforce exact one-hour intervals.');
}
if (!str_contains($source, "'cloudTimes' => \$catalogueTimes") ||
    !str_contains($source, "'sourceMode' => 'cloud-catalogue'")) {
    throw new RuntimeException('The public catalogue mode must expose genuine cloud timestamps to the home rain server.');
}
if (!str_contains($cronSource, "rain-server-timeline.json") ||
    !str_contains($cronSource, "if (\$rainServerTimelineValid)") ||
    !str_contains($cronSource, "'selected_times'")) {
    throw new RuntimeException('The cPanel prefetch worker must consume the authenticated rolling timeline manifest.');
}
if (!str_contains($cronSource, "refresh-lightning-native-local.sh")) {
    throw new RuntimeException('The existing independent lightning refresh must remain wired.');
}
if (str_contains($source, "gmdate('i:s', \\$timestamp) === '00:00'")) {
    throw new RuntimeException('Observed-frame selection must not require UTC hour-boundary timestamps.');
}

// A complete hourly sequence wins when both cadences are available.
$findSequence = static function (array $timestampSet, int $cadenceSeconds): ?array {
    $timestamps = array_map('intval', array_keys($timestampSet));
    rsort($timestamps, SORT_NUMERIC);
    foreach ($timestamps as $anchorTimestamp) {
        $candidateFrames = [];
        for ($slot = 0; $slot < 4; $slot++) {
            $requiredTimestamp = $anchorTimestamp - ($slot * $cadenceSeconds);
            if (!isset($timestampSet[$requiredTimestamp])) continue 2;
            $candidateFrames[] = $requiredTimestamp;
        }
        return $candidateFrames;
    }
    return null;
};
$anchor = (new DateTimeImmutable('2026-12-22T10:30:00Z'))->getTimestamp();
$cloudTimes = [];
for ($slot = 0; $slot < 4; $slot++) $cloudTimes[$anchor - ($slot * 3600)] = true;
for ($slot = 0; $slot < 4; $slot++) $cloudTimes[$anchor + 1800 - ($slot * 1800)] = true;
$hourly = $findSequence($cloudTimes, 3600);
if ($hourly === null || count($hourly) !== 4) {
    throw new RuntimeException('A complete hourly sequence must be selected when available.');
}
for ($slot = 1; $slot < 4; $slot++) {
    if (($hourly[$slot - 1] - $hourly[$slot]) !== 3600) {
        throw new RuntimeException('Hourly cadence must be exactly 60 minutes.');
    }
}

// With no complete hourly sequence, a complete 30-minute sequence is accepted.
$halfHourlyAnchor = (new DateTimeImmutable('2026-12-22T10:45:00Z'))->getTimestamp();
$halfHourlyTimes = [];
for ($slot = 0; $slot < 4; $slot++) $halfHourlyTimes[$halfHourlyAnchor - ($slot * 1800)] = true;
if ($findSequence($halfHourlyTimes, 3600) !== null) {
    throw new RuntimeException('The fallback fixture unexpectedly contains a complete hourly sequence.');
}
$halfHourly = $findSequence($halfHourlyTimes, 1800);
if ($halfHourly === null || count($halfHourly) !== 4) {
    throw new RuntimeException('The 30-minute fallback sequence was not selected.');
}
for ($slot = 1; $slot < 4; $slot++) {
    if (($halfHourly[$slot - 1] - $halfHourly[$slot]) !== 1800) {
        throw new RuntimeException('Fallback cadence must be exactly 30 minutes.');
    }
}

echo "Observed-frame hourly-first and 30-minute fallback checks passed.\n";

$h60bWorker = file_get_contents(dirname(__DIR__) . '/cron/refresh-h60b-native-local.sh');
if (!is_string($h60bWorker) ||
    !str_contains($h60bWorker, 'T[0-9]{2}:[0-9]{2}:00Z') ||
    !str_contains($h60bWorker, '${frame_time:14:2}Z')) {
    throw new RuntimeException('H60B worker must accept exact UTC minute-boundary frames and preserve minutes in native product stamps.');
}

$lightningPublisher = file_get_contents(dirname(__DIR__) . '/tools/mtg-lightning/publish_local.php');
if (!is_string($lightningPublisher) ||
    !str_contains($lightningPublisher, "preg_match('/^" . chr(92) . "d{4}-" . chr(92) . "d{2}-" . chr(92) . "d{2}T")) {
    throw new RuntimeException('MTG-LI publisher UTC timestamp parser must use single regex escapes.');
}
$utcPattern = '/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.[0-9]{1,6})?Z$/D';
foreach (['2026-12-23T00:15:00Z', '2026-12-23T00:30:00Z', '2026-12-23T00:45:00.123Z'] as $validUtc) {
    if (preg_match($utcPattern, $validUtc) !== 1) {
        throw new RuntimeException('MTG-LI UTC parser rejected valid timestamp: ' . $validUtc);
    }
}
if (preg_match($utcPattern, '2026-12-23T00:45:00+02:00') === 1) {
    throw new RuntimeException('MTG-LI UTC parser must reject non-Z timestamps.');
}
