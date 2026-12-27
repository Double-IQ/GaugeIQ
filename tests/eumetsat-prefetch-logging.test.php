<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$prefetch = file_get_contents($root . '/cron/prefetch-eumetsat-observations.php');
if (!is_string($prefetch)) {
    throw new RuntimeException('Could not read EUMETSAT prefetch source.');
}

$requiredPrefetch = [
    "$" . "logDirectory = dirname(__DIR__) . '/storage/logs';",
    "$" . "prefetchLogPath = $" . "logDirectory . '/eumetsat-prefetch.log';",
    "$" . "writePrefetchStage = static function",
    "'] [RAIN] [OK] '",
    "'frame_schedule_selected'",
    "'rain-and-cloud-source-downloads_completed'",
    'POST-DOWNLOAD PROCESSING STARTED',
    '[RAIN] [POST-DOWNLOAD] starting local cloud-mask and rainfall tile processing',
    "'cloud_tile_work_items' =>",
    "'rain_tile_work_items' =>",
    "'cloud-mask and rainfall tile processing completed'",
    "'cloud_tiles_completed' =>",
    "'rain_tiles_completed' =>",
    'starting cloud and precipitation tile verification',
    "'frame_tile_verification_completed'",
    'all frame tiles verified; publishing complete frame set',
    "'published_frame_set'",
    'POST-DOWNLOAD PROCESSING COMPLETED',
    'FILE_APPEND | LOCK_EX',
    "'feed_worker_failed'",
    "'tile_request_failed'",
    "'run_failed'",
    "'http_status' => $" . "last['status']",
    "'attempts' => $" . "last['attempts']",
    "'url_host' =>",
    "'url_path' =>",
    "'file' => $" . "last['file']",
    "'line' => $" . "last['line']",
    "'message' => 'EUMETSAT prefetch process completed successfully'",
    '$prefetchHadErrors = false;',
    'if (!$prefetchHadErrors)',
];
foreach ($requiredPrefetch as $needle) {
    if (!str_contains($prefetch, $needle)) {
        throw new RuntimeException('Rain prefetch log is missing required stage or diagnostic: ' . $needle);
    }
}

$workers = [
    'refresh-cloud-native-local.sh' => [
        'CLOUD | RUN STARTED',
        'CLOUD | POST-DOWNLOAD PROCESSING',
        'CLOUD | RUN COMPLETED',
        'CLOUD | RUN FAILED',
        'authentication',
        'product search',
        'product download',
        'archive extraction',
        'decoding product=$product_id frame=$frame_iso netcdf=$nc_path',
        'decoded_tile_count=',
        'output_bytes=',
        'cloud catalogue published products=',
        'catalogue publication',
    ],
    'refresh-lightning-native-local.sh' => [
        'LIGHTNING | RUN STARTED',
        'LIGHTNING | POST-DOWNLOAD PROCESSING',
        'LIGHTNING | RUN COMPLETED',
        'LIGHTNING | RUN FAILED',
        'authentication',
        'product search',
        'product download',
        'archive extraction',
        'BODY_chunks=$BODY_COUNT',
        'native NetCDF decode output_bytes=',
        'validated lightning publication target=$TARGET',
    ],
];
foreach ($workers as $workerFile => $stages) {
    $worker = file_get_contents($root . '/cron/' . $workerFile);
    if (!is_string($worker) ||
        !str_contains($worker, 'LOG_FILE="$LOG_DIR/eumetsat-prefetch.log"') ||
        !str_contains($worker, 'LOG_CAPTURE=') ||
        !str_contains($worker, 'exec >/dev/null 2>"$LOG_CAPTURE"') ||
        !str_contains($worker, 'process completed successfully') ||
        !str_contains($worker, 'log_stage_complete') ||
        !str_contains($worker, 'cat "$LOG_CAPTURE"') ||
        str_contains($worker, 'tee -a "$LOG_FILE"')) {
        throw new RuntimeException('Feed worker must use the shared log and retain detailed failure output: ' . $workerFile);
    }
    foreach ($stages as $stage) {
        if (!str_contains($worker, $stage)) {
            throw new RuntimeException('Feed worker is missing a labelled processing stage (' . $stage . '): ' . $workerFile);
        }
    }
    if (!str_contains($worker, '[OK]')) {
        throw new RuntimeException('Feed worker success stages must be visibly identifiable: ' . $workerFile);
    }
}

$expectedNewline = '$line . "' . '\\' . 'n", FILE_APPEND | LOCK_EX';
$doubleEscapedNewline = '$line . "' . '\\\\' . 'n", FILE_APPEND | LOCK_EX';
if (!str_contains($prefetch, $expectedNewline) || str_contains($prefetch, $doubleEscapedNewline)) {
    throw new RuntimeException('Persistent rain diagnostics must append real newline-delimited records.');
}

echo "EUMETSAT shared processing log tests passed.\n";
