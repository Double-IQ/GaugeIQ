<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$publisher = $root . '/tools/mtg-cloud/publish_cloud_catalogue.php';
$cacheBase = rtrim(sys_get_temp_dir(), '/') . '/gaugeiq-fci-catalogue-test-' . bin2hex(random_bytes(6));
$products = $cacheBase . '/eumetsat/cloud/products';
if (!mkdir($products, 0700, true) && !is_dir($products)) {
    throw new RuntimeException('Could not create isolated FCI catalogue test directory.');
}
$oldCacheBase = getenv('GAUGEIQ_WEATHER_MAP_CACHE');
putenv('GAUGEIQ_WEATHER_MAP_CACHE=' . $cacheBase);

function runCloudCataloguePublisher(string $publisher, string $input, int $cadence): array
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open([PHP_BINARY, $publisher, $input, (string)$cadence], $descriptors, $pipes, dirname(__DIR__));
    if (!is_resource($process)) throw new RuntimeException('Could not start cloud catalogue publisher test process.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

try {
    $baseEpoch = gmmktime(10, 20, 0, 12, 26, 2026);
    $lines = [];
    for ($offset = 3; $offset >= 0; $offset--) {
        $endEpoch = $baseEpoch - ($offset * 3600);
        $startEpoch = $endEpoch - 600;
        $startCompact = gmdate('YmdHis', $startEpoch);
        $endCompact = gmdate('YmdHis', $endEpoch);
        $productId = 'FCI2CLM_L2PF_OPE_' . $startCompact . '_' . $endCompact . '_N__O_0062_0000';
        $path = $products . '/' . $endCompact . '_test.nc';
        file_put_contents($path, 'validated-netcdf-product-' . $endCompact);
        $lines[] = implode("\t", [
            gmdate('Y-m-d\\TH:i:s\\Z', $endEpoch),
            $productId,
            $path,
            gmdate('Y-m-d\\TH:i:s\\Z', $startEpoch),
            gmdate('Y-m-d\\TH:i:s\\Z', $endEpoch),
        ]);
    }
    $stalePath = $products . '/stale-product.nc';
    file_put_contents($stalePath, 'stale');
    $input = $cacheBase . '/selected.tsv';
    file_put_contents($input, implode(PHP_EOL, $lines) . PHP_EOL);

    $result = runCloudCataloguePublisher($publisher, $input, 3600);
    if ($result['exit'] !== 0) {
        throw new RuntimeException('Valid cloud catalogue was rejected: ' . $result['stderr']);
    }
    $manifestPath = $cacheBase . '/eumetsat/cloud/latest.json';
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest) || count($manifest['frames'] ?? []) !== 4 ||
        (int)($manifest['cadenceSeconds'] ?? 0) !== 3600 ||
        ($manifest['source'] ?? '') !== 'MTG-FCI CLM NetCDF' ||
        is_file($stalePath)) {
        throw new RuntimeException('Published cloud catalogue is incomplete or did not prune stale products after publication.');
    }
    // The native selector emits newest-first. The publisher must accept
    // that order while still enforcing one consistent cadence direction.
    $descendingLines = array_reverse($lines);
    file_put_contents($input, implode(PHP_EOL, $descendingLines) . PHP_EOL);
    $descending = runCloudCataloguePublisher($publisher, $input, 3600);
    if ($descending['exit'] !== 0) {
        throw new RuntimeException('Valid newest-first cloud catalogue was rejected: ' . $descending['stderr']);
    }
    $descendingManifest = json_decode((string)file_get_contents($manifestPath), true);
    $expectedDescendingTimes = [];
    foreach (array_reverse(range(3, 0)) as $offset) {
        $expectedDescendingTimes[] = gmdate('Y-m-d\\TH:i:s\\Z', $baseEpoch - ($offset * 3600));
    }
    $actualDescendingTimes = array_column($descendingManifest['frames'] ?? [], 'time');
    if ($actualDescendingTimes !== $expectedDescendingTimes) {
        throw new RuntimeException('Newest-first cloud frame order was not preserved in the published manifest.');
    }
    $publishedContents = file_get_contents($manifestPath);

    $invalidLines = $lines;
    $parts = explode("\t", $invalidLines[2]);
    $parts[0] = gmdate('Y-m-d\\TH:i:s\\Z', $baseEpoch - 1800);
    $invalidLines[2] = implode("\t", $parts);
    file_put_contents($input, implode(PHP_EOL, $invalidLines) . PHP_EOL);
    $invalid = runCloudCataloguePublisher($publisher, $input, 3600);
    if ($invalid['exit'] === 0 || file_get_contents($manifestPath) !== $publishedContents) {
        throw new RuntimeException('Invalid replacement catalogue must fail without replacing the last-good manifest.');
    }

    echo "MTG-FCI cloud catalogue atomic publication checks passed." . PHP_EOL;
} finally {
    if ($oldCacheBase === false) putenv('GAUGEIQ_WEATHER_MAP_CACHE');
    else putenv('GAUGEIQ_WEATHER_MAP_CACHE=' . $oldCacheBase);
    if (is_dir($cacheBase)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($cacheBase, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) @rmdir($entry->getPathname());
            else @unlink($entry->getPathname());
        }
        @rmdir($cacheBase);
    }
}
