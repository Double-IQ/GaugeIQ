<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read EUMETSAT prefetch source.');
}
$required = [
    "'/storage/logs'",
    "'/eumetsat-prefetch.log'",
    "FILE_APPEND | LOCK_EX",
    "'feed_worker_failed'",
    "'tile_request_failed'",
    "'run_failed'",
    "'http_status' => \$last['status']",
    "'attempts' => \$last['attempts']",
    "'url_host' =>",
    "'url_path' =>",
    "'file' => \$last['file']",
    "'line' => \$last['line']",
];
foreach ($required as $needle) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('Persistent EUMETSAT diagnostics are missing required logging field/event: ' . $needle);
    }
}
if (!str_contains($source, '$line . "\\n", FILE_APPEND | LOCK_EX)') ||
    str_contains($source, '$line . "\\\\n", FILE_APPEND | LOCK_EX)') {
    throw new RuntimeException('Persistent EUMETSAT log must append one real newline-delimited JSON record per event.');
}
foreach (["'run_started'", "'feed_workers_finished'", "'frame_schedule_selected'", "'frame_prepared'", "'frame_set_verified'", "'published_set_replaced'", "'run_completed'"] as $successEvent) {
    if (str_contains($source, $successEvent)) {
        throw new RuntimeException('EUMETSAT log must remain error-only; found success event ' . $successEvent);
    }
}
echo "EUMETSAT prefetch logging tests passed.\n";
