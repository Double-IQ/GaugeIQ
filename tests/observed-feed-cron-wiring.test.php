<?php
declare(strict_types=1);

/** Ensure WMS cloud tiles and native lightning remain independent in the existing prefetch cron. */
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

if (!str_contains($prefetch, 'ObservedFeedWorkerRunner::runMany') ||
    !str_contains($prefetch, "refresh-lightning-native-local.sh") ||
    str_contains($prefetch, "refresh-cloud-native-local.sh") ||
    str_contains($prefetch, 'ObservedFeedWorkerRunner::run(') ||
    !str_contains($prefetch, "'msg_fes:clm'") ||
    !str_contains($prefetch, "'msg_fes:rgb_naturalenhncd'") ||
    str_contains($prefetch, 'decode_fci_cloud')) {
    throw new RuntimeException('The existing prefetch cron must fetch cloud mask/RGB from WMS and run only the independent native lightning worker.');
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
if (!str_contains($frames, "foreach (['msg_fes:clm', 'msg_fes:rgb_naturalenhncd'] as \$layerName)") ||
    !str_contains($frames, '$commonTimes = array_intersect_key($layerTimes[0], $layerTimes[1])') ||
    !str_contains($frames, 'ObservedRainfallMatcher::match($selectedTimestamps, $rainCandidateEpochs, 3600)')) {
    throw new RuntimeException('Cloud timestamps must be common to WMS mask/RGB, while optional rainfall is matched independently within one hour.');
}
echo "PASS: WMS cloud tiles, native lightning and optional rainfall remain independent.\n";
