<?php
declare(strict_types=1);

/**
 * Guard the scheduled entry points against worker calls accidentally being
 * swallowed by // comments (for example, when literal \\n text is committed).
 */
$checks = [
    __DIR__ . '/../cron/check-pressure.php' => 'refresh-lightning-native-local.sh',
    __DIR__ . '/../cron/prefetch-eumetsat-observations.php' => 'refresh-h60b-native-local.sh',
];

foreach ($checks as $path => $worker) {
    if (!is_file($path)) {
        throw new RuntimeException('Missing cron entry point: ' . $path);
    }

    $source = file_get_contents($path);
    if (!is_string($source)) {
        throw new RuntimeException('Could not read cron entry point: ' . $path);
    }

    $executable = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $executable .= $token[1];
        } else {
            $executable .= $token;
        }
    }

    if (!preg_match('/require_once\s+__DIR__\s*\.\s*[\'"]\.\.\/[\'"]\s*\.\s*[\'"]app\/ObservedFeedWorkerRunner\.php[\'"]\s*;/', $executable)) {
        throw new RuntimeException('Cron entry point does not executable-require ObservedFeedWorkerRunner: ' . basename($path));
    }

    if (!preg_match('/ObservedFeedWorkerRunner::run\s*\(\s*dirname\s*\(\s*__DIR__\s*\)\s*,\s*__DIR__\s*\.\s*[\'"]\.\/[\'"]\s*\.\s*[\'"]' . preg_quote($worker, '/') . '[\'"]\s*,/', $executable)) {
        throw new RuntimeException('Cron entry point does not execute the expected native worker: ' . basename($path));
    }
}

echo "PASS: both scheduled cron entry points execute their intended native observed-feed workers outside comments.\\n";
