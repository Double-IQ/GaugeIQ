<?php
declare(strict_types=1);

// Scan the observed-feed PHP and shell entry points that write diagnostics or API errors.
// Binary signatures, C escape sequences and regex fixtures are intentionally
// outside this focused log/output check and should be reviewed in their own context.
$paths = [
    'app/ObservedFeedWorkerRunner.php',
    'cron/prefetch-eumetsat-observations.php',
    'cron/refresh-cloud-native-local.sh',
    'cron/refresh-lightning-native-local.sh',
    'public/api/weather-map-lightning.php',
    'tools/mtg-lightning/extract_product_archives.php',
    'tools/mtg-lightning/publish_local.php',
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

echo 'Observed-feed logging newline-escape checks passed.' . PHP_EOL;
