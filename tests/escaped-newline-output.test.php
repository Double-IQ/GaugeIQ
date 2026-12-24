<?php
declare(strict_types=1);

/**
 * Catch accidental double-escaped newlines in PHP output/log statements.
 *
 * This intentionally checks output calls only: binary signatures and other
 * protocol strings may legitimately contain escaped CR/LF byte sequences.
 */
$roots = [__DIR__ . '/../cron'];
$files = [];
foreach ($roots as $root) {
    if (!is_dir($root)) {
        throw new RuntimeException('Missing PHP scan directory: ' . $root);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
sort($files);

$failures = [];
foreach ($files as $path) {
    $lines = file($path);
    if (!is_array($lines)) {
        throw new RuntimeException('Could not read PHP source: ' . $path);
    }
    foreach ($lines as $index => $line) {
        if (preg_match('/\\b(?:printf|fprintf|echo|error_log)\\b/', $line) !== 1) {
            continue;
        }
        // Four source backslashes here represent two literal backslashes.
        if (str_contains($line, '\\\\n') || str_contains($line, '\\\\r\\\\n')) {
            $failures[] = str_replace(dirname(__DIR__) . '/', '', $path) . ':' . ($index + 1);
        }
    }
}

if ($failures !== []) {
    throw new RuntimeException(
        "Possible double-escaped newline in PHP output/log statement: " . implode(', ', $failures)
    );
}

echo "PASS: no double-escaped newline sequences found in PHP cron output/log statements.\\n";
