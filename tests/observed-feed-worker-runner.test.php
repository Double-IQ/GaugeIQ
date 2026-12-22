<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/ObservedFeedWorkerRunner.php';

$root = sys_get_temp_dir() . '/gaugeiq-observed-worker-runner-' . bin2hex(random_bytes(5));
if (!mkdir($root, 0750, true) && !is_dir($root)) {
    throw new RuntimeException('Could not create worker runner fixture directory.');
}
try {
    $success = $root . '/success.sh';
    $failure = $root . '/failure.sh';
    file_put_contents($success, "#!/usr/bin/env bash\nexit 0\n");
    file_put_contents($failure, "#!/usr/bin/env bash\nexit 7\n");
    chmod($success, 0750);
    chmod($failure, 0750);

    if (!ObservedFeedWorkerRunner::run($root, $success, 'test success')) {
        throw new RuntimeException('Successful native worker should return true.');
    }
    if (ObservedFeedWorkerRunner::run($root, $failure, 'test failure')) {
        throw new RuntimeException('Failed native worker should return false.');
    }
    if (ObservedFeedWorkerRunner::run($root, '/etc/passwd', 'path escape')) {
        throw new RuntimeException('Worker outside project root must be rejected.');
    }
    echo "PASS: existing cPanel cron can invoke native workers, report failures without aborting, and reject paths outside GaugeIQ.\n";
} finally {
    @unlink($root . '/success.sh');
    @unlink($root . '/failure.sh');
    @rmdir($root);
}
