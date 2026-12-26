<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php publish_cloud_catalogue.php selected-products.tsv cadence-seconds\n");
    exit(2);
}

$root = dirname(__DIR__, 2);
$cacheBase = (string)(getenv('GAUGEIQ_WEATHER_MAP_CACHE') ?: ($root . '/storage/weather-map-cache'));
if ($cacheBase === '' || $cacheBase[0] !== '/') {
    fwrite(STDERR, "GAUGEIQ_WEATHER_MAP_CACHE must be an absolute path.\\n");
    exit(2);
}
$cacheRoot = rtrim($cacheBase, '/') . '/eumetsat/cloud';
$productsRoot = realpath($cacheRoot . '/products');
$inputPath = $argv[1];
$cadence = (int)$argv[2];
if (!in_array($cadence, [1800, 3600], true) ||
    !is_file($inputPath) ||
    $productsRoot === false ||
    !is_dir($productsRoot)) {
    fwrite(STDERR, "Cloud catalogue input, cadence or products directory is invalid.\n");
    exit(2);
}

$contents = file($inputPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (!is_array($contents) || count($contents) !== 4) {
    fwrite(STDERR, "Cloud catalogue must contain exactly four selected products.\n");
    exit(3);
}

$frames = [];
$previousEpoch = null;
$cadenceDirection = null;
$referencedPaths = [];
foreach ($contents as $line) {
    $parts = explode("\t", $line);
    if (count($parts) !== 5) {
        fwrite(STDERR, "Cloud catalogue line has an invalid field count.\n");
        exit(3);
    }
    [$time, $productId, $productPath, $productStart, $productEnd] = $parts;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $time, new DateTimeZone('UTC'));
    $startDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $productStart, new DateTimeZone('UTC'));
    $endDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $productEnd, new DateTimeZone('UTC'));
    $realPath = realpath($productPath);
    if (!$date instanceof DateTimeImmutable || $date->format('Y-m-d\\TH:i:s\\Z') !== $time ||
        !$startDate instanceof DateTimeImmutable || !$endDate instanceof DateTimeImmutable ||
        $endDate <= $startDate || trim($productId) === '' ||
        $realPath === false || !str_starts_with($realPath, $productsRoot . DIRECTORY_SEPARATOR) ||
        !is_file($realPath) || filesize($realPath) < 1) {
        fwrite(STDERR, "Cloud product metadata or file path is invalid for {$time}.\n");
        exit(3);
    }
    $epoch = $date->getTimestamp();
    if ($previousEpoch !== null) {
        $delta = $epoch - $previousEpoch;
        $direction = $delta <=> 0;
        if (abs($delta) !== $cadence ||
            ($cadenceDirection !== null && $direction !== $cadenceDirection)) {
            fwrite(STDERR, "Cloud product timestamps do not form the selected cadence.\n");
            exit(3);
        }
        $cadenceDirection = $direction;
    }
    $previousEpoch = $epoch;
    $referencedPaths[$realPath] = true;
    $frames[] = [
        'time' => $time,
        'cloudObservationTime' => $endDate->format('Y-m-d\\TH:i:s\\Z'),
        'productId' => $productId,
        'productPath' => $realPath,
        'productStart' => $startDate->format('Y-m-d\\TH:i:s\\Z'),
        'productEnd' => $endDate->format('Y-m-d\\TH:i:s\\Z'),
        'cloudSource' => 'MTG-FCI CLM NetCDF',
    ];
}

$manifest = [
    'schemaVersion' => 1,
    'source' => 'MTG-FCI CLM NetCDF',
    'collection' => 'EO:EUM:DAT:0678',
    'updatedAt' => gmdate('c'),
    'cadenceSeconds' => $cadence,
    'frames' => $frames,
];
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$manifestPath = $cacheRoot . '/latest.json';
$tmpPath = $manifestPath . '.tmp-' . getmypid();
if (file_put_contents($tmpPath, $json . PHP_EOL, LOCK_EX) !== strlen($json . PHP_EOL) ||
    !rename($tmpPath, $manifestPath)) {
    @unlink($tmpPath);
    fwrite(STDERR, "Could not atomically publish MTG-FCI cloud catalogue.\n");
    exit(4);
}

// Prune only after the new complete catalogue is visible. Never delete the
// previous published products before the replacement manifest is committed.
$iterator = new DirectoryIterator($productsRoot);
foreach ($iterator as $entry) {
    if ($entry->isDot() || !$entry->isFile()) continue;
    $path = realpath($entry->getPathname());
    if ($path !== false && !isset($referencedPaths[$path])) @unlink($path);
}

printf("Published four MTG-FCI CLM frames at %d-second cadence.\n", $cadence);
