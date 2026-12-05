<?php
declare(strict_types=1);

/**
 * Import a completed midpoint package generated locally on the cPanel host.
 * The active animation pointer is replaced only after all seven frames have
 * been copied and verified. Existing generations remain readable meanwhile.
 */

function gaugeiqMidpointPngFiles(string $directory): array
{
    if (!is_dir($directory)) return [];
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'png') continue;
        $path = $file->getPathname();
        $signature = file_get_contents($path, false, null, 0, 8);
        if ($signature !== "\x89PNG\r\n\x1a\n" || (int)$file->getSize() <= 8) {
            throw new RuntimeException('Invalid PNG in midpoint package: ' . $path);
        }
        $files[] = substr($path, strlen(rtrim($directory, '/') . '/') );
    }
    sort($files, SORT_STRING);
    return $files;
}

function gaugeiqMidpointCopyTree(string $source, string $destination): void
{
    if (!is_dir($source)) throw new RuntimeException('Missing midpoint tile directory: ' . $source);
    if (!is_dir($destination) && !mkdir($destination, 0750, true) && !is_dir($destination)) {
        throw new RuntimeException('Could not create midpoint generation directory.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $destination . '/' . substr($item->getPathname(), strlen(rtrim($source, '/') . '/'));
        if ($item->isDir()) {
            if (!is_dir($target) && !mkdir($target, 0750, true) && !is_dir($target)) {
                throw new RuntimeException('Could not create midpoint tile subdirectory.');
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                throw new RuntimeException('Could not create midpoint tile parent directory.');
            }
            if (!copy($item->getPathname(), $target)) throw new RuntimeException('Could not copy midpoint tile.');
        }
    }
}

function gaugeiqMidpointRemoveTree(string $path): void
{
    if (!is_dir($path)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}

function gaugeiqImportEumetsatMidpoints(array $config, PDO $pdo): void
{
    $cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__) . '/storage/weather-map-cache'));
    if ($cacheBase === '' || $cacheBase[0] !== '/') throw new RuntimeException('Invalid weather-map cache directory.');
    $eumetsatRoot = rtrim($cacheBase, '/') . '/eumetsat';
    $incomingRoot = $eumetsatRoot . '/midpoint-incoming';
    $jobsRoot = $eumetsatRoot . '/midpoint-jobs';
    if (!is_dir($incomingRoot) || !is_dir($jobsRoot)) return;

    require_once __DIR__ . '/../app/WeatherMapRegionSettings.php';
    foreach (['1', '2'] as $locationId) {
        $requestPath = $jobsRoot . '/location-' . $locationId . '.json';
        if (!is_file($requestPath)) continue;
        $request = json_decode((string)file_get_contents($requestPath), true);
        if (!is_array($request)) continue;
        $jobId = (string)($request['jobId'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $jobId) !== 1) continue;
        $package = $incomingRoot . '/' . $locationId . '/' . $jobId;
        $manifestPath = $package . '/manifest.json';
        if (!is_file($manifestPath)) continue;
        $manifest = json_decode((string)file_get_contents($manifestPath), true);
        if (!is_array($manifest) ||
            (int)($manifest['schemaVersion'] ?? 0) !== 1 ||
            (string)($manifest['jobId'] ?? '') !== $jobId ||
            (int)($manifest['locationId'] ?? 0) !== (int)$locationId ||
            (string)($manifest['regionHash'] ?? '') !== (string)($request['regionHash'] ?? '') ||
            !is_array($manifest['sourceObservations'] ?? null) ||
            !is_array($manifest['interpolatedFrames'] ?? null) ||
            !is_array($manifest['sourcePreparedAt'] ?? null) ||
            array_map('strval', $manifest['sourcePreparedAt']) !== array_map('strval', $request['sourcePreparedAt'] ?? []) ||
            count($manifest['sourcePreparedAt']) !== 4 ||
            count($manifest['sourceObservations']) !== 4 ||
            count($manifest['interpolatedFrames']) !== 3) {
            error_log('GaugeIQ midpoint import rejected: invalid package manifest for location ' . $locationId);
            continue;
        }

        $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId, $config);
        $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));
        if ($regionHash !== (string)$request['regionHash'] ||
            array_map('strval', $request['times'] ?? []) !== array_map(
                static fn(array $item): string => (string)($item['time'] ?? ''),
                $manifest['sourceObservations']
            )) {
            error_log('GaugeIQ midpoint import deferred: source schedule or region changed for location ' . $locationId);
            continue;
        }
        foreach ($bounds as $index => $value) {
            if (!isset($manifest['regionBounds'][$index]) ||
                abs((float)$manifest['regionBounds'][$index] - (float)$value) > 0.000001) {
                error_log('GaugeIQ midpoint import rejected: region bounds mismatch for location ' . $locationId);
                continue 2;
            }
        }

        $times = array_map(static fn(array $item): string => (string)$item['time'], $manifest['sourceObservations']);
        $valid = true;
        $expectedTilePaths = null;
        for ($index = 0; $index < 3; $index++) {
            $mid = $manifest['interpolatedFrames'][$index];
            $start = new DateTimeImmutable($times[$index]);
            $end = new DateTimeImmutable($times[$index + 1]);
            $expected = $start->getTimestamp() + intdiv($end->getTimestamp() - $start->getTimestamp(), 2);
            $actual = (new DateTimeImmutable((string)($mid['time'] ?? '')))->getTimestamp();
            if ($actual !== $expected ||
                (string)($mid['sourceStart'] ?? '') !== $times[$index] ||
                (string)($mid['sourceEnd'] ?? '') !== $times[$index + 1] ||
                (float)($mid['fraction'] ?? 0) !== 0.5) {
                $valid = false;
                break;
            }
            $key = gmdate('YmdHi', $expected);
            $rainDir = $package . '/precipitation/' . $key;
            $cloudDir = $package . '/cloud_cover/' . $key;
            $rainFiles = gaugeiqMidpointPngFiles($rainDir);
            $cloudFiles = gaugeiqMidpointPngFiles($cloudDir);
            if ($rainFiles === [] || $rainFiles !== $cloudFiles ||
                count($rainFiles) !== (int)($mid['rainfallTileCount'] ?? -1) ||
                count($cloudFiles) !== (int)($mid['cloudTileCount'] ?? -1) ||
                ($expectedTilePaths !== null && $rainFiles !== $expectedTilePaths)) {
                $valid = false;
                break;
            }
            $expectedTilePaths ??= $rainFiles;
        }
        if ($valid && is_array($expectedTilePaths)) {
            foreach ($times as $sourceIndex => $sourceTime) {
                $sourceKey = gmdate('YmdHi', (new DateTimeImmutable($sourceTime))->getTimestamp());
                $sourceRoot = $eumetsatRoot . '/' . $regionHash . '/' . $sourceKey;
                $sourceMarkerPath = $eumetsatRoot . '/prepared/' . hash('sha256', $sourceTime . '|' . $regionHash) . '.json';
                $sourceMarker = is_file($sourceMarkerPath)
                    ? json_decode((string)file_get_contents($sourceMarkerPath), true)
                    : null;
                $markerBounds = is_array($sourceMarker['bounds'] ?? null) ? $sourceMarker['bounds'] : [];
                $markerBoundsMatch = count($markerBounds) === 4;
                foreach ($bounds as $boundIndex => $boundValue) {
                    if (!isset($markerBounds[$boundIndex]) ||
                        abs((float)$markerBounds[$boundIndex] - (float)$boundValue) > 0.000001) {
                        $markerBoundsMatch = false;
                        break;
                    }
                }
                if (!is_array($sourceMarker) ||
                    (string)($sourceMarker['time'] ?? '') !== $sourceTime ||
                    (string)($sourceMarker['preparedAt'] ?? '') !== (string)$manifest['sourcePreparedAt'][$sourceIndex] ||
                    (int)($sourceMarker['minZoom'] ?? 0) !== 2 ||
                    (int)($sourceMarker['maxZoom'] ?? 0) !== 4 ||
                    !$markerBoundsMatch) {
                    $valid = false;
                    break;
                }
                $sourceRain = gaugeiqMidpointPngFiles($sourceRoot . '/precipitation');
                $sourceCloud = gaugeiqMidpointPngFiles($sourceRoot . '/cloud_cover');
                if ($sourceRain !== $expectedTilePaths || $sourceCloud !== $expectedTilePaths) {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            error_log('GaugeIQ midpoint import rejected: midpoint timestamps or tile coverage are incomplete for location ' . $locationId);
            continue;
        }

        // The four genuine endpoint tiles are copied into the same immutable
        // generation as the synthetic tiles. This lets the previous generation
        // remain usable after the ordinary hourly cache rotates its four frames.
        $generation = substr(hash('sha256', $jobId . '|' . hash_file('sha256', $manifestPath)), 0, 24);
        $regionDirectory = $eumetsatRoot . '/' . $regionHash;
        $animationsDirectory = $regionDirectory . '/animations';
        if (!is_dir($animationsDirectory) && !mkdir($animationsDirectory, 0750, true) && !is_dir($animationsDirectory)) {
            throw new RuntimeException('Could not create immutable animation cache directory.');
        }
        $staging = $animationsDirectory . '/.staging-' . $generation;
        $final = $animationsDirectory . '/' . $generation;
        if (is_dir($final)) {
            // A retry after a completed copy is safe; verify below using its manifest.
            gaugeiqMidpointRemoveTree($staging);
        } else {
            gaugeiqMidpointRemoveTree($staging);
            if (!mkdir($staging, 0750, true) && !is_dir($staging)) throw new RuntimeException('Could not stage midpoint generation.');
            for ($index = 0; $index < 7; $index++) {
                $frameDir = $staging . '/frame-' . $index;
                if (($index % 2) === 0) {
                    $sourceIndex = intdiv($index, 2);
                    $timeKey = gmdate('YmdHi', (new DateTimeImmutable($times[$sourceIndex]))->getTimestamp());
                    $sourceRoot = $regionDirectory . '/' . $timeKey;
                    foreach (['precipitation', 'cloud_cover'] as $variable) {
                        gaugeiqMidpointCopyTree($sourceRoot . '/' . $variable, $frameDir . '/' . $variable);
                    }
                } else {
                    $midIndex = intdiv($index, 2);
                    $midTime = (new DateTimeImmutable((string)$manifest['interpolatedFrames'][$midIndex]['time']))->getTimestamp();
                    $midKey = gmdate('YmdHi', $midTime);
                    gaugeiqMidpointCopyTree($package . '/precipitation/' . $midKey, $frameDir . '/precipitation');
                    gaugeiqMidpointCopyTree($package . '/cloud_cover/' . $midKey, $frameDir . '/cloud_cover');
                }
                foreach (['precipitation', 'cloud_cover'] as $variable) {
                    if (gaugeiqMidpointPngFiles($frameDir . '/' . $variable) === []) {
                        throw new RuntimeException('An imported animation frame is missing a weather layer.');
                    }
                }
            }
            if (!rename($staging, $final)) throw new RuntimeException('Could not atomically publish midpoint tile generation.');
        }

        $frames = [];
        for ($index = 0; $index < 7; $index++) {
            if (($index % 2) === 0) {
                $sourceIndex = intdiv($index, 2);
                $frames[] = [
                    'slot' => $index, 'type' => 'past', 'frameKind' => 'observed',
                    'time' => $times[$sourceIndex], 'cachePath' => 'animations/' . $generation . '/frame-' . $index,
                    'source' => 'EUMETSAT MSG satellite observation', 'preparedAt' => $generation,
                ];
            } else {
                $midIndex = intdiv($index, 2);
                $mid = $manifest['interpolatedFrames'][$midIndex];
                $frames[] = [
                    'slot' => $index, 'type' => 'past', 'frameKind' => 'interpolated',
                    'time' => (string)$mid['time'],
                    'sourceStart' => (string)$mid['sourceStart'], 'sourceEnd' => (string)$mid['sourceEnd'],
                    'cachePath' => 'animations/' . $generation . '/frame-' . $index,
                    'source' => 'Interpolated between EUMETSAT observations', 'preparedAt' => $generation,
                ];
            }
            $frames[$index]['regionBounds'] = $bounds;
            $frames[$index]['serverProxy'] = true;
        }
        $published = [
            'schemaVersion' => 1, 'generation' => $generation,
            'locationId' => (int)$locationId, 'regionHash' => $regionHash,
            'bounds' => $bounds, 'sourceObservations' => $times,
            'sourcePreparedAt' => array_values($manifest['sourcePreparedAt']),
            'frames' => $frames, 'publishedAt' => gmdate('c'),
        ];
        $preparedDirectory = $eumetsatRoot . '/prepared';
        if (!is_dir($preparedDirectory) && !mkdir($preparedDirectory, 0750, true) && !is_dir($preparedDirectory)) {
            throw new RuntimeException('Could not create midpoint publication directory.');
        }
        $immutablePath = $preparedDirectory . '/animation-' . $regionHash . '-' . $generation . '.json';
        $encoded = json_encode($published, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp = $immutablePath . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($tmp, $encoded, LOCK_EX) !== strlen($encoded) || !rename($tmp, $immutablePath)) {
            @unlink($tmp);
            throw new RuntimeException('Could not publish midpoint animation manifest.');
        }
        $activePath = $preparedDirectory . '/active-animation-' . $regionHash . '.json';
        $activeTmp = $activePath . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $activeJson = json_encode(['generation' => $generation, 'publishedAt' => gmdate('c')], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($activeTmp, $activeJson, LOCK_EX) !== strlen($activeJson) || !rename($activeTmp, $activePath)) {
            @unlink($activeTmp);
            throw new RuntimeException('Could not atomically switch the active midpoint animation.');
        }

        @unlink($requestPath);
        gaugeiqMidpointRemoveTree($package);
        error_log('GaugeIQ published seven-frame EUMETSAT animation for location ' . $locationId . ' generation ' . $generation);
    }
}
