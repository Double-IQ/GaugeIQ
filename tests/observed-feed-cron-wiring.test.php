<?php
declare(strict_types=1);

/** Ensure both optional native observation workers run from the existing satellite prefetch cron. */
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
foreach (['refresh-h60b-native-local.sh', 'refresh-lightning-native-local.sh'] as $worker) {
    $call = "ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/" . $worker . "',";
    if (!str_contains($prefetch, $call)) {
        throw new RuntimeException('Satellite prefetch does not execute native worker: ' . $worker);
    }
}
if (str_contains($pressure, 'refresh-lightning-native-local.sh')) {
    throw new RuntimeException('Lightning worker is still coupled to the pressure-monitor cron.');
}
if (!str_contains($prefetch, 'GAUGEIQ_OBSERVATION_FRAME_TIMES') ||
    !str_contains($prefetch, '3600') ||
    !str_contains($prefetch, '\$schedule[\\'frames\\'][\$slot][\\'time\\'] = \$scheduledTime')) {
    throw new RuntimeException('Native workers and all locations are not pinned to the same exact hourly observation schedule.');
}
echo "PASS: H60B and MTG-LI workers run from the existing satellite prefetch cron with shared hourly timestamps.\n";
