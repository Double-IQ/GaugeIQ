<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$extractor = $root . '/tools/mtg-lightning/extract_product_archives.php';
$publisher = $root . '/tools/mtg-lightning/publish_local.php';
if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "ZipArchive extension unavailable in test runtime.\n");
    exit(1);
}
$temp = sys_get_temp_dir() . '/gaugeiq-mtg-native-test-' . bin2hex(random_bytes(5));
$downloads = $temp . '/downloads';
$extracted = $temp . '/extracted';
$cache = $temp . '/cache';
mkdir($downloads, 0700, true);

function runPhpScript(string $script, array $arguments): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($arguments as $argument) {
        $command .= ' ' . escapeshellarg($argument);
    }
    exec($command . ' 2>&1', $output, $status);
    return [$status, implode("\n", $output)];
}

try {
    $validZip = $downloads . '/valid.zip';
    $zip = new ZipArchive();
    if ($zip->open($validZip, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Could not create valid ZIP fixture.');
    }
    $zip->addFromString('manifest.xml', '<product>first</product>');
    $zip->addFromString('EOPMetadata.xml', '<metadata>first</metadata>');
    $zip->addFromString('BODY/chunk-BODY-1.nc', 'netcdf-fixture-1');
    $zip->addFromString('TRAIL/summary.nc', 'summary-fixture');
    $zip->close();

    // EUMETSAT repeats root-level manifest.xml and EOPMetadata.xml in each
    // product archive. Ignore those catalogue files, but extract unique BODY
    // chunks and retain strict duplicate protection for actual product data.
    $secondZip = new ZipArchive();
    if ($secondZip->open($downloads . '/second.zip', ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Could not create second product ZIP fixture.');
    }
    $secondZip->addFromString('manifest.xml', '<product>second</product>');
    $secondZip->addFromString('EOPMetadata.xml', '<metadata>second</metadata>');
    $secondZip->addFromString('BODY/chunk-BODY-2.nc', 'netcdf-fixture-2');
    $secondZip->close();

    [$status, $output] = runPhpScript($extractor, [$downloads, $extracted]);
    if ($status !== 0 ||
        !is_file($extracted . '/BODY/chunk-BODY-1.nc') ||
        !is_file($extracted . '/BODY/chunk-BODY-2.nc') ||
        is_file($extracted . '/manifest.xml') ||
        is_file($extracted . '/EOPMetadata.xml')) {
        throw new RuntimeException("Multi-product extraction with repeated manifests failed: $output");
    }

    $unsafeDownloads = $temp . '/unsafe-downloads';
    mkdir($unsafeDownloads, 0700, true);
    $unsafeZip = new ZipArchive();
    if ($unsafeZip->open($unsafeDownloads . '/unsafe.zip', ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Could not create unsafe ZIP fixture.');
    }
    $unsafeZip->addFromString('../outside.txt', 'must-not-escape');
    $unsafeZip->close();
    [$unsafeStatus] = runPhpScript($extractor, [$unsafeDownloads, $temp . '/unsafe-extracted']);
    if ($unsafeStatus === 0 || is_file($temp . '/outside.txt')) {
        throw new RuntimeException('Path traversal archive was not rejected safely.');
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $validPayload = [
        'schema_version' => 1,
        'generated_at' => $now->format('Y-m-d\\TH:i:s\\Z'),
        'source_coverage_start' => $now->modify('-10 minutes')->format('Y-m-d\\TH:i:s\\Z'),
        'source_coverage_end' => $now->modify('-5 minutes')->format('Y-m-d\\TH:i:s\\Z'),
        'count' => 1,
        'detections' => [[
            'id' => 'fixture-flash',
            'time' => $now->modify('-7 minutes')->format('Y-m-d\\TH:i:s.000\\Z'),
            'latitude' => -33.0,
            'longitude' => 27.9,
            'radiance' => 1.25,
        ]],
    ];
    $staged = $temp . '/latest.json';
    file_put_contents($staged, json_encode($validPayload, JSON_THROW_ON_ERROR));
    [$status, $output] = runPhpScript($publisher, [$staged, $cache]);
    if ($status !== 0 || !is_file($cache . '/latest.json')) {
        throw new RuntimeException("Valid lightning payload publication failed: $output");
    }
    $publishedBefore = file_get_contents($cache . '/latest.json');

    $invalidPayloads = [];
    $invalidCoordinate = $validPayload;
    $invalidCoordinate['detections'][0]['latitude'] = 91.0;
    $invalidPayloads['out-of-range latitude'] = $invalidCoordinate;
    $invalidTimestamp = $validPayload;
    $invalidTimestamp['detections'][0]['time'] = 'not-a-utc-timestamp';
    $invalidPayloads['malformed detection timestamp'] = $invalidTimestamp;
    $duplicateId = $validPayload;
    $duplicateId['detections'][] = $duplicateId['detections'][0];
    $duplicateId['count'] = 2;
    $invalidPayloads['duplicate detection ID'] = $duplicateId;
    $reversedCoverage = $validPayload;
    $reversedCoverage['source_coverage_start'] = $now->modify('-2 minutes')->format('Y-m-d\\TH:i:s\\Z');
    $reversedCoverage['source_coverage_end'] = $now->modify('-8 minutes')->format('Y-m-d\\TH:i:s\\Z');
    $invalidPayloads['reversed source coverage'] = $reversedCoverage;

    foreach ($invalidPayloads as $label => $invalidPayload) {
        file_put_contents($staged, json_encode($invalidPayload, JSON_THROW_ON_ERROR));
        [$invalidStatus] = runPhpScript($publisher, [$staged, $cache]);
        if ($invalidStatus === 0 || file_get_contents($cache . '/latest.json') !== $publishedBefore) {
            throw new RuntimeException("Publisher accepted $label or replaced the last known-good cache.");
        }
    }

    $stalePayload = $validPayload;
    $stalePayload['source_coverage_end'] = $now->modify('-61 minutes')->format('Y-m-d\\TH:i:s\\Z');
    file_put_contents($staged, json_encode($stalePayload, JSON_THROW_ON_ERROR));
    [$staleStatus] = runPhpScript($publisher, [$staged, $cache]);
    if ($staleStatus === 0 || file_get_contents($cache . '/latest.json') !== $publishedBefore) {
        throw new RuntimeException('Stale lightning data replaced the last known-good cache.');
    }

    echo "PASS: safe ZIP extraction, traversal rejection, strict lightning schema/record validation, freshness and last-known-good cache preservation.\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($temp);
}
