<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read EUMETSAT prefetch source.');
}
$required = [
    "'/storage/logs'",
    "'/eumetsat-prefetch.log'",
    'LOG_FILE="$LOG_DIR/eumetsat-prefetch.log"',
    "'[CLOUD] [OK]'",
    "'[LIGHTNING] [OK]'",
    "'[RAIN] [OK]'",
    'CLOUD | RUN STARTED',
    'CLOUD | RUN COMPLETED',
    'CLOUD | RUN FAILED',
    'LIGHTNING | RUN STARTED',
    'LIGHTNING | RUN COMPLETED',
    'LIGHTNING | RUN FAILED',
    "'type' => 'stage_completed'",
    "'run_completed'",    "'rain-and-cloud-source-downloads_completed'",
    "'tile_recolouring_completed'",
    "'frame_tile_verification_completed'",
    "'published_frame_set'",
    'FILE_APPEND | LOCK_EX',
    "'feed_worker_failed'",
    "'tile_request_failed'",
    "'run_failed'",
    "'http_status' => \$last['status']",
    "'attempts' => \$last['attempts']",
    "'url_host' =>",
    "'url_path' =>",
    "'file' => \$last['file']",
    "'line' => \$last['line']",
    "'message' => 'EUMETSAT prefetch process completed successfully'",
    '$prefetchHadErrors = false;',
    'if (!$prefetchHadErrors)',
];
foreach ($required as $needle) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('Persistent EUMETSAT diagnostics are missing required logging field/event: ' . $needle);
    }
}
$expectedAppend = '$line . "' . '\\' . 'n", FILE_APPEND | LOCK_EX';
$doubleEscapedAppend = '$line . "' . '\\\\' . 'n", FILE_APPEND | LOCK_EX';
if (!str_contains($source, $expectedAppend) || str_contains($source, $doubleEscapedAppend)) {
    throw new RuntimeException('Persistent EUMETSAT log must append one real newline-delimited JSON record per event.');
}
foreach (["'run_started'", "'feed_workers_finished'", "'frame_schedule_selected'", "'frame_prepared'", "'frame_set_verified'", "'published_set_replaced'", "'run_completed'"] as $successEvent) {
    if (str_contains($source, $successEvent)) {
        throw new RuntimeException('EUMETSAT log must not record individual successful steps: ' . $successEvent);
    }
}
foreach (['refresh-cloud-native-local.sh', 'refresh-lightning-native-local.sh'] as $workerFile) {
    $worker = file_get_contents(__DIR__ . '/../cron/' . $workerFile);
    if (!is_string($worker) ||
        !str_contains($worker, 'LOG_FILE="$LOG_DIR/eumetsat-prefetch.log"') ||
        !str_contains($worker, 'LOG_CAPTURE=') ||
        !str_contains($worker, 'exec >/dev/null 2>"$LOG_CAPTURE"') ||
        !str_contains($worker, 'process completed successfully') ||
        !str_contains($worker, 'log_stage_complete') ||
        !str_contains($worker, 'cat "$LOG_CAPTURE"') ||
        str_contains($worker, 'tee -a "$LOG_FILE"')) {
        throw new RuntimeException('Feed worker log must retain failure output and emit only one success line: ' . $workerFile);
    }
}
echo "EUMETSAT and feed-worker logging tests passed.\\n";
