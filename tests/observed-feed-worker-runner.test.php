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
    $firstMarker = $root . '/first-started';
    $secondMarker = $root . '/second-started';
    $first = $root . '/first.sh';
    $second = $root . '/second.sh';
    file_put_contents($first, "#!/usr/bin/env bash\nprintf first > " . escapeshellarg($firstMarker) . "\nsleep 1\nexit 0\n");
    file_put_contents($second, "#!/usr/bin/env bash\nprintf second > " . escapeshellarg($secondMarker) . "\nsleep 1\nexit 9\n");
    chmod($first, 0750);
    chmod($second, 0750);
    $parallelResults = ObservedFeedWorkerRunner::runMany($root, [
        ['script' => $first, 'label' => 'parallel success'],
        ['script' => $second, 'label' => 'parallel failure'],
    ]);
    if (($parallelResults['parallel success'] ?? null) !== true ||
        ($parallelResults['parallel failure'] ?? null) !== false ||
        !is_file($firstMarker) || !is_file($secondMarker)) {
        throw new RuntimeException('Both independent feed workers must start even when one exits unsuccessfully.');
    }
    echo "PASS: native workers run concurrently, failures remain isolated, and paths outside GaugeIQ are rejected.\n";
} finally {
    @unlink($root . '/success.sh');
    @unlink($root . '/failure.sh');
    @unlink($root . '/first.sh');
    @unlink($root . '/second.sh');
    @unlink($root . '/first-started');
    @unlink($root . '/second-started');
    @rmdir($root);
}
