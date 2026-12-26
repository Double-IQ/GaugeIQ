<?php
declare(strict_types=1);

/** Ensure the existing prefetch cron keeps lightning independent of rainfall. */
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
if (!str_contains($prefetch, $lightningCall)) {
    throw new RuntimeException('The existing satellite prefetch cron must continue to refresh lightning independently.');
}
$h60bCall = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-h60b-native-local.sh',";
if (str_contains($prefetch, $h60bCall)) {
    throw new RuntimeException('The cPanel prefetch cron must not invoke a retired H60B native worker.');
}
if (str_contains($pressure, 'refresh-lightning-native-local.sh')) {
    throw new RuntimeException('Lightning worker is still coupled to the pressure-monitor cron.');
}
if (str_contains($prefetch, "\$_GET['selected_times'] =") ||
    !str_contains($prefetch, 'Cloud-frame publication is independent of the optional legacy rain timeline.')) {
    throw new RuntimeException('Cloud-frame scheduling must not depend on a home rain-server selected-times manifest.');
}
if (!str_contains($frames, 'ObservedRainfallMatcher::match($selectedTimestamps, $rainCandidateEpochs, 3600)')) {
    throw new RuntimeException('The frames API must match optional rain imagery independently within one hour of cloud frames.');
}
if (!str_contains($prefetch, '$workerScheduleTimes')) {
    throw new RuntimeException('The independent lightning worker must receive the current cloud-frame schedule.');
}

echo "PASS: cloud scheduling is independent; lightning remains on its own local worker schedule.\n";
