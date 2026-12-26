<?php
declare(strict_types=1);

// This focused scan covers PHP and shell sources that write rain-server diagnostics.
// Binary signatures, C escape sequences and regex fixtures are intentionally
// outside this log/output check and should be reviewed in their own context.
$paths = [
    'app/RainServerLogger.php',
    'cron/prefetch-eumetsat-observations.php',
    'public/api/rain-server-ingest.php',
    'public/api/rain-server-timeline.php',
    'public/api/rain-server-status.php',
    'tools/h60b-home-server/sync-h60b-to-cpanel.sh',
];

foreach ($paths as $relativePath) {
    $absolutePath = dirname(__DIR__) . '/' . $relativePath;
    $contents = file_get_contents($absolutePath);
    if (!is_string($contents)) {
        throw new RuntimeException('Could not read logging source for escape check: ' . $relativePath);
    }
    foreach (preg_split('/\\r?\\n/', $contents) as $index => $line) {
        if (str_contains($line, '\\\\n')) {
            throw new RuntimeException(
                'Possible double-escaped newline (literal \\\\n) in logging source at ' .
                $relativePath . ':' . ($index + 1) .
                '. Use a single newline escape, or document an intentional literal backslash-n exception.'
            );
        }
    }
}

echo 'Rain-server logging newline-escape checks passed.' . PHP_EOL;
