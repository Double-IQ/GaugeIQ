<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/GaugeIQUpdater.php';

function assertGaugeUpdaterCache(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/gaugeiq-updater-cache-' . bin2hex(random_bytes(5));
mkdir($root . '/config', 0750, true);
file_put_contents(
    $root . '/config/local.php',
    "<?php\nreturn ['github_actions' => ['token' => 'test-fine-grained-token']];\n"
);

try {
    $updater = new GaugeIQUpdater($root);

    $tokenProperty = new ReflectionProperty(GaugeIQUpdater::class, 'githubToken');
    $tokenProperty->setAccessible(true);
    assertGaugeUpdaterCache(
        $tokenProperty->getValue($updater) === 'test-fine-grained-token',
        'The updater did not load the configured GitHub Actions token.'
    );

    $release = [
        'latest_version' => '1.0.999',
        'release_tag' => 'v1.0.999',
        'release_url' => 'https://github.com/Double-IQ/GaugeIQ/releases/tag/v1.0.999',
        'package_url' => 'https://github.com/Double-IQ/GaugeIQ/releases/download/v1.0.999/GaugeIQ-1.0.999.zip',
        'checksum_url' => 'https://github.com/Double-IQ/GaugeIQ/releases/download/v1.0.999/GaugeIQ-1.0.999.zip.sha256',
        'assets_ready' => true,
    ];
    $writeMethod = new ReflectionMethod(GaugeIQUpdater::class, 'writeReleaseCache');
    $writeMethod->setAccessible(true);
    $writeMethod->invoke($updater, $release);

    $cached = $updater->latestReleaseInfo();
    assertGaugeUpdaterCache(
        $cached === $release,
        'A fresh release metadata cache was not used by the update check.'
    );

    $incompleteRelease = [
        'latest_version' => '1.0.1000',
        'release_tag' => 'v1.0.1000',
        'release_url' => 'https://github.com/Double-IQ/GaugeIQ/releases/tag/v1.0.1000',
        'package_url' => null,
        'checksum_url' => null,
        'assets_ready' => false,
    ];
    $writeMethod->invoke($updater, $incompleteRelease);
    $readMethod = new ReflectionMethod(GaugeIQUpdater::class, 'readReleaseCache');
    $readMethod->setAccessible(true);
    $afterIncompleteWrite = $readMethod->invoke($updater);
    assertGaugeUpdaterCache(
        is_array($afterIncompleteWrite) &&
        ($afterIncompleteWrite['release']['latest_version'] ?? '') === '1.0.999' &&
        ($afterIncompleteWrite['release']['assets_ready'] ?? false) === true,
        'An incomplete release overwrote the last verified package cache.'
    );

    echo "GaugeIQ updater release-cache tests passed.\n";
} finally {
    @unlink($root . '/storage/update/latest-release.json');
    @rmdir($root . '/storage/update');
    @rmdir($root . '/storage');
    @unlink($root . '/config/local.php');
    @rmdir($root . '/config');
    @rmdir($root);
}
