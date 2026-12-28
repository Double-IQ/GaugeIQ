<?php
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
$configPath = __DIR__ . '/../../config/local.php';

function observationTileFail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message;
    exit;
}

try {
    $requestMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($requestMethod, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        observationTileFail(405, 'Method not allowed.');
    }
    $time = (string)($_GET['time'] ?? '');
    $variable = (string)($_GET['variable'] ?? '');
    $locationId = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT);
    if ($locationId === null) $locationId = filter_var($_GET['location_id'] ?? null, FILTER_VALIDATE_INT);
    if ($locationId === false || $locationId === null || !in_array($locationId, [1, 2], true)) {
        observationTileFail(400, 'Invalid GaugeIQ location.');
    }
    $z = filter_input(INPUT_GET, 'z', FILTER_VALIDATE_INT);
    $x = filter_input(INPUT_GET, 'x', FILTER_VALIDATE_INT);
    $y = filter_input(INPUT_GET, 'y', FILTER_VALIDATE_INT);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $time ||
        !in_array($variable, ['precipitation', 'cloud_cover'], true) ||
        $z === false || $z === null || $z !== 2 ||
        $x === false || $x === null || $y === false || $y === null) {
        observationTileFail(400, 'Invalid EUMETSAT observation tile request.');
    }
    $count = 1 << $z;
    if ($x < 0 || $x >= $count || $y < 0 || $y >= $count) {
        observationTileFail(404, 'Tile is outside the tile matrix.');
    }

    if (!is_file($configPath)) observationTileFail(503, 'GaugeIQ is not installed.');
    $config = require $configPath;
    require_once __DIR__ . '/../../app/Database.php';
    require_once __DIR__ . '/../../app/WeatherMapRegionSettings.php';
    $pdo = (new Database($config))->pdo();
    // Match the exact location/config fallback used by the frames API and prefetch job.
    // Without $config, locations that rely on config/local.php resolve to default bounds,
    // so the tile endpoint looks in a different region-hash cache directory.
    $regionBounds = WeatherMapRegionSettings::get($pdo, (int)$locationId, $config);
    $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
    $cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheBase === '' || $cacheBase[0] !== '/') observationTileFail(500, 'Invalid weather-map cache directory.');
    $cacheRoot = rtrim($cacheBase, '/') . '/eumetsat';
    $regionDirectory = $cacheRoot . '/' . $regionHash;
    $frameCacheDirectory = $regionDirectory . '/' . $date->format('YmdHi');
    $directory = $frameCacheDirectory . '/' . $variable . '/' . $z . '/' . $x;
    $generation = trim((string)($_GET['v'] ?? ''));

    $rainObservationTime = null;
    if ($variable === 'precipitation' && preg_match('/^[a-f0-9]{24}$/', $generation) !== 1) {
        $preparedDirectory = $cacheRoot . '/prepared';
        $markerPath = $preparedDirectory . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
        $markerContents = is_file($markerPath) ? file_get_contents($markerPath) : false;
        $marker = is_string($markerContents) ? json_decode($markerContents, true) : null;
        $candidateRainTime = is_array($marker) ? (string)($marker['precipitationObservationTime'] ?? '') : '';
        $candidateRainDate = $candidateRainTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $candidateRainTime, new DateTimeZone('UTC'))
            : false;
        $rainOffsetSeconds = $candidateRainDate instanceof DateTimeImmutable
            ? abs($date->getTimestamp() - $candidateRainDate->getTimestamp())
            : PHP_INT_MAX;
        $rainAgeMinutes = $candidateRainDate instanceof DateTimeImmutable
            ? (int)floor($rainOffsetSeconds / 60)
            : -1;
        if (!is_array($marker) ||
            ($marker['time'] ?? '') !== $time ||
            ($marker['rainfallSource'] ?? '') !== 'EUMETSAT WMS satellite imagery' ||
            ($marker['precipitationSource'] ?? null) !== 'EUMETSAT WMS satellite imagery' ||
            !(bool)($marker['precipitationAvailable'] ?? false) ||
            !($candidateRainDate instanceof DateTimeImmutable) ||
            $candidateRainDate->format('Y-m-d\TH:i:s\Z') !== $candidateRainTime ||
            $rainOffsetSeconds > 3600 ||
            (int)($marker['precipitationAgeMinutes'] ?? -1) !== $rainAgeMinutes) {
            observationTileFail(503, 'Satellite-image rainfall tile is not prepared for this cloud frame.');
        }
        $rainObservationTime = $candidateRainTime;
    }

    $cloudTileMarkerValue = '';
    $cloudTileMarkerSuffix = '.cloud-colour-v19';
    if ($variable === 'cloud_cover' && preg_match('/^[a-f0-9]{24}$/', $generation) !== 1) {
        $preparedDirectory = $cacheRoot . '/prepared';
        $markerPath = $preparedDirectory . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
        $markerContents = is_file($markerPath) ? file_get_contents($markerPath) : false;
        $marker = is_string($markerContents) ? json_decode($markerContents, true) : null;
        if (!is_array($marker) || ($marker['time'] ?? '') !== $time) {
            observationTileFail(503, 'Prepared cloud tile marker is missing or invalid.');
        }

        $cloudObservationTime = (string)($marker['cloudObservationTime'] ?? '');
        $naturalColourObservationTime = (string)($marker['naturalColourObservationTime'] ?? '');
        $cloudProductId = (string)($marker['cloudProductId'] ?? '');
        $cloudObservationDate = $cloudObservationTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $cloudObservationTime, new DateTimeZone('UTC'))
            : false;
        $naturalColourObservationDate = $naturalColourObservationTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $naturalColourObservationTime, new DateTimeZone('UTC'))
            : false;
        $cloudTileStyleVersion = (int)($marker['cloudStyleVersion'] ?? 0);

        if (($marker['cloudSource'] ?? '') === 'MTG-FCI CLM NetCDF' &&
            in_array($cloudTileStyleVersion, [16, 17, 18], true)) {
            // Transition fallback: keep serving the previous complete FCI tiles
            // until the new WMS mask/RGB frame set has been published atomically.
            if (trim($cloudProductId) === '' ||
                !$cloudObservationDate instanceof DateTimeImmutable ||
                $cloudObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $cloudObservationTime) {
                observationTileFail(503, 'Retained native FCI cloud tile has invalid product provenance.');
            }
            if ($cloudTileStyleVersion === 16) $cloudTileMarkerSuffix = '.cloud-colour-v16';
            elseif ($cloudTileStyleVersion === 17) $cloudTileMarkerSuffix = '.cloud-colour-v17';
            else $cloudTileMarkerSuffix = '.cloud-colour-v18';
            $cloudTileMarkerValue = 'fci-netcdf-v1:' . $cloudObservationTime . ':product:' .
                substr(hash('sha256', $cloudProductId), 0, 12);
            if ($naturalColourObservationDate instanceof DateTimeImmutable &&
                $naturalColourObservationDate->format('Y-m-d\\TH:i:s\\Z') === $naturalColourObservationTime &&
                abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) <= 600 &&
                (int)($marker['naturalColourAgeMinutes'] ?? -1) === (int)floor(abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) / 60)) {
                $cloudTileMarkerValue .= $cloudTileStyleVersion === 18
                    ? ':natural-colour-enhanced-v1:rgb:' . $naturalColourObservationTime
                    : ($cloudTileStyleVersion === 17 ? ':geocolour-v1:rgb:' : ':rgb:') . $naturalColourObservationTime;
            }
        } elseif (($marker['cloudSource'] ?? '') === 'EUMETSAT WMS cloud mask' &&
            $cloudTileStyleVersion === 19) {
            if (!$cloudObservationDate instanceof DateTimeImmutable ||
                $cloudObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $cloudObservationTime ||
                $cloudObservationTime !== $time ||
                !$naturalColourObservationDate instanceof DateTimeImmutable ||
                $naturalColourObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $naturalColourObservationTime ||
                abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) > 600 ||
                (int)($marker['naturalColourAgeMinutes'] ?? -1) !== (int)floor(abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) / 60)) {
                observationTileFail(503, 'EUMETSAT WMS cloud tile is not prepared with matching mask and RGB provenance.');
            }
            $cloudTileMarkerValue = 'wms-clm-v1:' . $cloudObservationTime .
                ':natural-colour-enhanced-v1:rgb:' . $naturalColourObservationTime;
        } elseif ($cloudTileStyleVersion === 14 && !isset($marker['cloudSource'])) {
            $publishedSetPath = $preparedDirectory . '/published-set-' . $regionHash . '.json';
            $publishedSet = is_file($publishedSetPath)
                ? json_decode((string)file_get_contents($publishedSetPath), true)
                : null;
            $legacyPublishedFrame = null;
            foreach (is_array($publishedSet['frames'] ?? null) ? $publishedSet['frames'] : [] as $publishedFrame) {
                if ((string)($publishedFrame['time'] ?? '') === $time &&
                    (string)($publishedFrame['preparedAt'] ?? '') === (string)($marker['preparedAt'] ?? '')) {
                    $legacyPublishedFrame = $publishedFrame;
                    break;
                }
            }
            if (isset($publishedSet['cloudSource']) || !is_array($legacyPublishedFrame) ||
                ($generation !== '' && $generation !== (string)($marker['preparedAt'] ?? ''))) {
                observationTileFail(503, 'Legacy cloud tile is no longer part of the published last-good set.');
            }
            $cloudTileMarkerValue = 'v14';
            $cloudTileMarkerSuffix = '.cloud-colour-v14';
        } else {
            observationTileFail(503, 'Cloud tile is not from a supported published generation.');
        }
    }

    // Legacy animation URLs carry the published generation. Resolve their
    // timestamp and rainfall observation through that immutable generation
    // manifest so old clients can finish loading the previous complete set.
    if (preg_match('/^[a-f0-9]{24}$/', $generation) === 1) {
        $manifestPath = $cacheRoot . '/prepared/animation-' . $regionHash . '-' . $generation . '.json';
        $manifest = is_file($manifestPath)
            ? json_decode((string)file_get_contents($manifestPath), true)
            : null;
        $matchedFrame = null;
        foreach (is_array($manifest['frames'] ?? null) ? $manifest['frames'] : [] as $frame) {
            if ((string)($frame['time'] ?? '') === $time &&
                (string)($frame['preparedAt'] ?? '') === $generation) {
                $matchedFrame = $frame;
                break;
            }
        }
        $cachePath = is_array($matchedFrame) ? (string)($matchedFrame['cachePath'] ?? '') : '';
        if ($cachePath === '' ||
            preg_match('~^animations/' . preg_quote($generation, '~') . '/frame-[0-6]$~', $cachePath) !== 1) {
            observationTileFail(503, 'The requested animation frame is not part of a published generation.');
        }
        $frameCacheDirectory = $regionDirectory . '/' . $cachePath;
        if ($variable === 'cloud_cover') {
            $cloudObservationTime = (string)($matchedFrame['cloudObservationTime'] ?? '');
            $naturalColourObservationTime = (string)($matchedFrame['naturalColourObservationTime'] ?? '');
            $cloudProductId = (string)($matchedFrame['cloudProductId'] ?? '');
            $cloudObservationDate = $cloudObservationTime !== ''
                ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $cloudObservationTime, new DateTimeZone('UTC'))
                : false;
            $naturalColourObservationDate = $naturalColourObservationTime !== ''
                ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $naturalColourObservationTime, new DateTimeZone('UTC'))
                : false;
            $cloudTileStyleVersion = (int)($matchedFrame['cloudStyleVersion'] ?? 0);

            if (($matchedFrame['cloudSource'] ?? '') === 'MTG-FCI CLM NetCDF' &&
                in_array($cloudTileStyleVersion, [16, 17, 18], true)) {
                if (trim($cloudProductId) === '' ||
                    !$cloudObservationDate instanceof DateTimeImmutable ||
                    $cloudObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $cloudObservationTime) {
                    observationTileFail(503, 'Retained native FCI cloud tile is not part of the requested published generation.');
                }
                if ($cloudTileStyleVersion === 16) $cloudTileMarkerSuffix = '.cloud-colour-v16';
                elseif ($cloudTileStyleVersion === 17) $cloudTileMarkerSuffix = '.cloud-colour-v17';
                else $cloudTileMarkerSuffix = '.cloud-colour-v18';
                $cloudTileMarkerValue = 'fci-netcdf-v1:' . $cloudObservationTime . ':product:' .
                    substr(hash('sha256', $cloudProductId), 0, 12);
                if ($naturalColourObservationDate instanceof DateTimeImmutable &&
                    $naturalColourObservationDate->format('Y-m-d\\TH:i:s\\Z') === $naturalColourObservationTime &&
                    abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) <= 600 &&
                    (int)($matchedFrame['naturalColourAgeMinutes'] ?? -1) === (int)floor(abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) / 60)) {
                    $cloudTileMarkerValue .= $cloudTileStyleVersion === 18
                        ? ':natural-colour-enhanced-v1:rgb:' . $naturalColourObservationTime
                        : ($cloudTileStyleVersion === 17 ? ':geocolour-v1:rgb:' : ':rgb:') . $naturalColourObservationTime;
                }
            } elseif (($matchedFrame['cloudSource'] ?? '') === 'EUMETSAT WMS cloud mask' &&
                $cloudTileStyleVersion === 19) {
                if (!$cloudObservationDate instanceof DateTimeImmutable ||
                    $cloudObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $cloudObservationTime ||
                    $cloudObservationTime !== $time ||
                    !$naturalColourObservationDate instanceof DateTimeImmutable ||
                    $naturalColourObservationDate->format('Y-m-d\\TH:i:s\\Z') !== $naturalColourObservationTime ||
                    abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) > 600 ||
                    (int)($matchedFrame['naturalColourAgeMinutes'] ?? -1) !== (int)floor(abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) / 60)) {
                    observationTileFail(503, 'EUMETSAT WMS cloud tile is not part of the requested published generation.');
                }
                $cloudTileMarkerValue = 'wms-clm-v1:' . $cloudObservationTime .
                    ':natural-colour-enhanced-v1:rgb:' . $naturalColourObservationTime;
            } else {
                observationTileFail(503, 'Cloud tile is not part of the requested published generation.');
            }
        }
        if ($variable === 'precipitation') {
            $rainObservationTime = (string)($matchedFrame['precipitationObservationTime'] ?? '');
            $candidateRainDate = $rainObservationTime !== ''
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $rainObservationTime, new DateTimeZone('UTC'))
                : false;
            $rainOffsetSeconds = $candidateRainDate instanceof DateTimeImmutable
                ? abs($date->getTimestamp() - $candidateRainDate->getTimestamp())
                : PHP_INT_MAX;
            $rainAgeMinutes = $candidateRainDate instanceof DateTimeImmutable
                ? (int)floor($rainOffsetSeconds / 60)
                : -1;
            if (($matchedFrame['rainfallSource'] ?? '') !== 'EUMETSAT WMS satellite imagery' ||
                ($matchedFrame['precipitationSource'] ?? null) !== 'EUMETSAT WMS satellite imagery' ||
                !(bool)($matchedFrame['precipitationAvailable'] ?? false) ||
                !($candidateRainDate instanceof DateTimeImmutable) ||
                $candidateRainDate->format('Y-m-d\TH:i:s\Z') !== $rainObservationTime ||
                $rainOffsetSeconds > 3600 ||
                (int)($matchedFrame['precipitationAgeMinutes'] ?? -1) !== $rainAgeMinutes) {
                observationTileFail(503, 'Satellite-image rainfall tile is not prepared for this published animation frame.');
            }
        }
    }

    if ($variable === 'precipitation') {
        $rainDateForPath = $rainObservationTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $rainObservationTime, new DateTimeZone('UTC'))
            : false;
        if (!$rainDateForPath instanceof DateTimeImmutable) {
            observationTileFail(503, 'Satellite-image rainfall observation timestamp is invalid.');
        }
        $directory = $frameCacheDirectory . '/precipitation/' . $rainDateForPath->format('YmdHi') . '/' . $z . '/' . $x;
    } else {
        $directory = $frameCacheDirectory . '/cloud_cover/' . $z . '/' . $x;
    }

    // This endpoint is strictly read-only: only the hourly server prefetcher
    // creates cache directories and files. Native prepared coverage is limited to z2 only.
    if ($z !== 2 || !is_dir($directory)) {
        observationTileFail(503, 'Observed tile has not been prepared by the server yet.');
    }
    $path = $directory . '/' . $y . '.png';
    if ($variable === 'cloud_cover') {
        $cloudTileMarker = $path . $cloudTileMarkerSuffix;
        $cloudTileMarkerContents = is_file($cloudTileMarker) ? trim((string)@file_get_contents($cloudTileMarker)) : '';
        // Only matching WMS cloud-mask and Natural Colour Enhanced RGB tiles are valid.
        $cloudTileSize = is_file($path) ? @getimagesize($path) : false;
        if ($cloudTileMarkerValue === '' || !str_contains($cloudTileMarkerValue, ':rgb:') ||
            $cloudTileMarkerContents !== $cloudTileMarkerValue ||
            !is_array($cloudTileSize) ||
            (int)$cloudTileSize[0] !== 1024 ||
            (int)$cloudTileSize[1] !== 1024) {
            observationTileFail(503, 'Prepared EUMETSAT WMS cloud tile failed provenance or dimension validation.');
        }
    }
    if ($variable === 'precipitation') {
        $rainTileMarker = $path . '.precip-colour-v2';
        $rainTileMarkerValue = is_file($rainTileMarker) ? trim((string)@file_get_contents($rainTileMarker)) : '';
        $rainTileSize = is_file($path) ? @getimagesize($path) : false;
        if ($rainTileMarkerValue !== 'wms-v2:' . $rainObservationTime ||
            !is_array($rainTileSize) ||
            (int)$rainTileSize[0] !== 1024 ||
            (int)$rainTileSize[1] !== 1024) {
            observationTileFail(503, 'Prepared satellite-image rainfall tile failed provenance or dimension validation.');
        }
    }
    // Validate the current server file before evaluating conditional requests.
    // The frame timestamp and XYZ address can stay identical after Flush All,
    // even though the PNG has been rebuilt with different processing. An ETag
    // based only on the address would therefore let browsers reuse stale pixels.
    if (!is_file($path)) {
        observationTileFail(503, 'Observed tile has not been prepared by the server yet.');
    }
    $size = filesize($path);
    $signature = file_get_contents($path, false, null, 0, 8);
    if ($size === false || $size <= 8 || $signature !== "\x89PNG\r\n\x1a\n") {
        observationTileFail(503, 'Prepared observation tile is invalid.');
    }
    $contentHash = hash_file('sha256', $path);
    if (!is_string($contentHash)) {
        observationTileFail(503, 'Could not verify the prepared observation tile.');
    }
    $etag = '"' . $contentHash . '"';
    header('ETag: ' . $etag);
    // Revalidate on every use. A rebuilt PNG at the same frame/XYZ URL must
    // replace an older browser-cached tile rather than remain immutable.
    // The URL includes the prepared-frame version. A changed tile receives a
    // new versioned URL, so unchanged PNGs can safely stay in the browser cache.
    header('Cache-Control: private, max-age=86400, immutable');
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: image/png');
    header('Content-Length: ' . (string)$size);
    if ($requestMethod !== 'HEAD') readfile($path);
} catch (Throwable $error) {
    error_log('GaugeIQ EUMETSAT observation tile failed: ' . $error->getMessage());
    observationTileFail(503, 'EUMETSAT observation tile is temporarily unavailable.');
}
