<?php
declare(strict_types=1);

/** Ensure the existing prefetch cron runs cloud and lightning acquisition independently. */
$root = dirname(__DIR__);
$prefetchPath = $root . '/cron/prefetch-eumetsat-observations.php';
$pressurePath = $root . '/cron/check-pressure.php';
$framesPath = $root . '/public/api/weather-map-frames.php';

foreach ([$prefetchPath, $pressurePath, $framesPath] as $path) {
    if (!is_file($path)) throw new RuntimeException('Missing observed-feed source: ' . $path);
}

$stripComments = static function (string $path): string {
    $source = file_get_contents($path);
    if (!is_string($source)) throw new RuntimeException('Could not read source: ' . basename($path));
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
$frames = $stripComments($framesPath);

$lightningCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-lightning-native-local.sh',";
$cloudCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-cloud-native-local.sh',";
if (!str_contains($prefetch, $lightningCall) || !str_contains($prefetch, $cloudCall)) {
    throw new RuntimeException('The existing satellite prefetch cron must invoke independent cloud and lightning workers.');
}
if (str_contains($prefetch, '$workerScheduleTimes') ||
    str_contains($prefetch, 'GAUGEIQ_OBSERVATION_FRAME_TIMES')) {
    throw new RuntimeException('Lightning acquisition must not depend on the cloud animation timestamp schedule.');
}
$h60bCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-h60b-native-local.sh',";
if (str_contains($prefetch, $h60bCall)) {
    throw new RuntimeException('The cPanel prefetch cron must not invoke a retired H60B native worker.');
}
if (str_contains($pressure, 'refresh-lightning-native-local.sh')) {
    throw new RuntimeException('Lightning worker is still coupled to the pressure-monitor cron.');
}
if (str_contains($prefetch, "\$_GET['selected_times'] =") ||
    preg_match('/if\\s*\\(!\\$rainServerTimelineValid\\)\\s*\\{[^}]*\\breturn\\b/s', $prefetch) === 1) {
    throw new RuntimeException('Cloud-frame scheduling must not depend on a home rain-server selected-times manifest.');
}
if (!str_contains($frames, 'ObservedRainfallMatcher::match($selectedTimestamps, $rainCandidateEpochs, 3600)')) {
    throw new RuntimeException('The frames API must match optional rain imagery independently within one hour of cloud frames.');
}
if (!str_contains($prefetch, '$workerScheduleTimes')) {
    throw new RuntimeException('The independent lightning worker must receive the current cloud-frame schedule.');
}

echo "PASS: cloud scheduling is independent; lightning remains on its own local worker schedule.\n";
