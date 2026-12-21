<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/GaugeIQUpdater.php';

function assertGaugeUpdaterLock(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/gaugeiq-updater-lock-' . bin2hex(random_bytes(5));
mkdir($root . '/storage/update', 0750, true);
$lockPath = $root . '/storage/update/update.lock';
file_put_contents($lockPath, 'stale-process');
touch($lockPath, time() - 7200);

$first = new GaugeIQUpdater($root);
$second = new GaugeIQUpdater($root);
$prepare = new ReflectionMethod(GaugeIQUpdater::class, 'prepareWorkspace');
$release = new ReflectionMethod(GaugeIQUpdater::class, 'releaseLock');
$prepare->setAccessible(true);
$release->setAccessible(true);

try {
    // An old lock file must not block a new process just because it exists.
    $prepare->invoke($first);

    $blocked = false;
    try {
        $prepare->invoke($second);
    } catch (RuntimeException $e) {
        $blocked = str_contains($e->getMessage(), 'already in progress');
    }
    assertGaugeUpdaterLock($blocked, 'A concurrent updater was not blocked by the active OS lock.');

    $release->invoke($first);
    $prepare->invoke($second);
    $release->invoke($second);

    echo "GaugeIQ updater lock tests passed.\n";
} finally {
    $release->invoke($first);
    $release->invoke($second);
    @unlink($lockPath);
    @rmdir($root . '/storage/update');
    @rmdir($root . '/storage');
    @rmdir($root);
}
