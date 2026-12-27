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
    "'run_started'",
    "'feed_workers_finished'",
    "'frame_schedule_selected'",
    "'tile_http_attempt_failed'",
    "'frame_prepared'",
    "'frame_set_verified'",
    "'published_set_replaced'",
    "'run_failed'",
    "'run_completed'",
    "'http_status' => \$status",
    "'url_host' =>",
    "'url_path' =>",
    "'published_set_path' => \$publishedSetPath",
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
echo "EUMETSAT prefetch logging tests passed.\n";
