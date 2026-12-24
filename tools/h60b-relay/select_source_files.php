<?php
declare(strict_types=1);

/**
 * Validate the H60B source relay manifest and print its source filenames.
 * Output is deliberately plain text for the cPanel Bash worker.
 */
if ($argc !== 2 || !is_file($argv[1])) {
    fwrite(STDERR, "Usage: select_source_files.php <manifest.json>\n");
    exit(2);
}
$data = json_decode((string)file_get_contents($argv[1]), true);
if (!is_array($data) || ($data['source'] ?? '') !== 'H-SAF H60B original NetCDF' || !is_array($data['frames'] ?? null)) {
    fwrite(STDERR, "Invalid H60B source relay manifest.\n");
    exit(1);
}
$count = 0;
foreach ($data['frames'] as $frame) {
    if (!is_array($frame)) continue;
    $name = (string)($frame['source_file'] ?? '');
    $time = (string)($frame['time'] ?? '');
    if (preg_match('/^h60_\d{8}_\d{4}_fdk\.nc\.gz$/D', $name) !== 1 ||
        preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:00Z$/D', $time) !== 1) continue;
    echo $name, "\n";
    $count++;
}
if ($count === 0) {
    fwrite(STDERR, "H60B source manifest contains no valid frames.\n");
    exit(1);
}
