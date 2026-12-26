<?php
declare(strict_types=1);

/** Ensure H60B comes only from the home rain server and lightning stays independent. */
$prefetchPath = __DIR__ . '/../cron/prefetch-eumetsat-observations.php';
$pressurePath = __DIR__ . '/../cron/check-pressure.php';
foreach ([$prefetchPath, $pressurePath] as $path) {
    if (!is_file($path)) throw new RuntimeException('Missing cron entry point: ' . $path);
}
$stripComments = static function (string $path): string {
    $source = file_get_contents($path);
    if (!is_string($source)) throw new RuntimeException('Could not read cron entry point: ' . basename($path));
    $executable = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
            $executable .= $token[1];
        } else {
            $executable .= $token;
        }
    }
    return $executable;
};
$prefetch = $stripComments($prefetchPath);
$pressure = $stripComments($pressurePath);

$lightningCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-lightning-native-local.sh',";
if (!str_contains($prefetch, $lightningCall)) {
    throw new RuntimeException('The existing satellite prefetch cron must continue to refresh lightning independently.');
}
$h60bCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-h60b-native-local.sh',";
if (str_contains($prefetch, $h60bCall)) {
    throw new RuntimeException('The cPanel prefetch cron must not acquire H60B; the home rain server is the sole source.');
}
if (str_contains($pressure, 'refresh-lightning-native-local.sh')) {
    throw new RuntimeException('Lightning worker is still coupled to the pressure-monitor cron.');
}
foreach ([
    'rain-server-timeline.json',
    "'selected_times'",
    'ObservedFrameTimeline::select($rainServerTimelineTimes, $exactRainTimes)',
    'H60BNativeGridArchive::pathForObservation($cloudTime, $prefetchCacheRoot)',
    'GAUGEIQ_OBSERVATION_FRAME_TIMES',
    '$workerScheduleTimes',
] as $required) {
    if (!str_contains($prefetch, $required)) {
        throw new RuntimeException('The prefetch cron is missing home-timeline or independent-lightning wiring: ' . $required);
    }
}
if (!str_contains($prefetch, 'if (!$rainServerTimelineValid)') ||
    !str_contains($prefetch, 'last published cloud/rain animation is retained')) {
    throw new RuntimeException('A missing home-server timeline must preserve the last published animation.');
}
echo "PASS: home server is the sole H60B source; lightning remains on its independent prefetch schedule.\n";
