<?php
declare(strict_types=1);

/**
 * Hourly server-side preparation of EUMETSAT observation tiles.
 * The browser-facing tile API is cache-only; this job is the only code path
 * that downloads observation imagery from EUMETSAT.
 */
// This trusted internal job is allowed to request the source schedule before its frames are prepared.
// The public API never defines this flag, so browser clients remain cache-marker gated.
if (!defined('GAUGEIQ_EUMETSAT_PREFETCH')) define('GAUGEIQ_EUMETSAT_PREFETCH', true);

$config = require __DIR__ . '/../config/local.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/WeatherMapRegionSettings.php';

$pdo = (new Database($config))->pdo();
$locations = ['1'];
$stmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
$stmt->execute(['second_location_enabled']);
if ((string)$stmt->fetchColumn() === '1') $locations[] = '2';

$cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__) . '/storage/weather-map-cache'));
if ($cacheBase === '' || $cacheBase[0] !== '/') throw new RuntimeException('Invalid weather-map cache directory.');
$prefetchCacheRoot = rtrim($cacheBase, '/') . '/eumetsat';
if (!is_dir($prefetchCacheRoot) && !mkdir($prefetchCacheRoot, 0750, true) && !is_dir($prefetchCacheRoot)) {
    throw new RuntimeException('EUMETSAT cache directory is unavailable.');
}

// Prevent overlapping hourly runs from duplicating upstream requests or racing
// prepared-frame publication. Acquire this before touching shared status so a
// skipped overlapping run cannot overwrite the active run's progress or result.
$prefetchLock = fopen($prefetchCacheRoot . '/prefetch.lock', 'c');
if ($prefetchLock === false || !flock($prefetchLock, LOCK_EX | LOCK_NB)) {
    if (is_resource($prefetchLock)) fclose($prefetchLock);
    error_log('GaugeIQ EUMETSAT prefetch skipped: another run is still active.');
    echo "EUMETSAT_PREFETCH_SKIPPED_LOCK_BUSY\n";
    return;
}

$statusPath = dirname(__DIR__) . '/storage/eumetsat-prefetch-status.json';
$statusDir = dirname($statusPath);
if (!is_dir($statusDir)) @mkdir($statusDir, 0750, true);
$prefetchStartedAt = gmdate('c');
$prefetchDiagnostics = [];
$locationProgress = [];
$publishTileProgress = static function () use ($statusPath, $prefetchStartedAt, &$prefetchDiagnostics, &$locationProgress): void {
    $total = max(1, (int)($locationProgress['total_tiles'] ?? 1));
    $completed = min($total, (int)($locationProgress['completed_tiles'] ?? 0));
    $locationProgress['percent'] = (int)floor(($completed / $total) * 100);
    $state = [
        'status' => 'running', 'started_at' => $prefetchStartedAt,
        'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
        'diagnostics' => $prefetchDiagnostics, 'progress' => $locationProgress,
    ];
    $tmp = $statusPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $json, LOCK_EX) === strlen($json)) @rename($tmp, $statusPath);
    else @unlink($tmp);
};
$writePrefetchStatus = static function (array $state) use ($statusPath): void {
    // Diagnostic/status writes must not erase the last published live progress.
    if (!array_key_exists('progress', $state) && is_file($statusPath)) {
        $previous = json_decode((string)@file_get_contents($statusPath), true);
        if (is_array($previous) && isset($previous['progress'])) $state['progress'] = $previous['progress'];
    }
    $tmp = $statusPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $json, LOCK_EX) === strlen($json)) @rename($tmp, $statusPath);
    else @unlink($tmp);
};
$writePrefetchStatus([
    'status' => 'running', 'started_at' => $prefetchStartedAt,
    'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
    'progress' => ['stage' => 'initialising', 'completed_tiles' => 0, 'total_tiles' => 0, 'percent' => 0],
]);
register_shutdown_function(static function () use ($statusPath, $prefetchStartedAt, $prefetchDiagnostics, $writePrefetchStatus): void {
    $current = is_file($statusPath) ? json_decode((string)@file_get_contents($statusPath), true) : null;
    if (is_array($current) && ($current['status'] ?? '') === 'running') {
        $last = error_get_last();
        $writePrefetchStatus([
            'status' => 'failed', 'started_at' => $prefetchStartedAt, 'finished_at' => gmdate('c'),
            'run_type' => $current['run_type'] ?? 'scheduled',
            'message' => $last ? (string)$last['message'] : 'Prefetch ended before completion.',
            'diagnostics' => $current['diagnostics'] ?? [],
            'progress' => $current['progress'] ?? null,
        ]);
    }
});
// Recolour the four EUMETSAT cloud-mask classes for GaugeIQ:
// clear land = muted green, clear water = muted blue, cloud = satellite RGB,
// with opaque white fallback; transparent/no-data pixels remain transparent.
$recolourCloudMask = static function (string $png, ?string $satellitePng = null): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) return null;
    $source = @imagecreatefromstring($png);
    if ($source === false) return null;
    $satellite = is_string($satellitePng) ? @imagecreatefromstring($satellitePng) : false;
    $width = imagesx($source);
    $height = imagesy($source);
    if ($satellite !== false && (imagesx($satellite) !== $width || imagesy($satellite) !== $height)) {
        imagedestroy($satellite);
        $satellite = false;
    }
    $target = imagecreatetruecolor($width, $height);
    imagealphablending($target, false);
    imagesavealpha($target, true);
    for ($py = 0; $py < $height; $py++) {
        for ($px = 0; $px < $width; $px++) {
            $rgba = imagecolorsforindex($source, imagecolorat($source, $px, $py));
            $r = $rgba['red']; $g = $rgba['green']; $b = $rgba['blue']; $a = $rgba['alpha'];
            if ($a < 127) {
                // The source WMS classes are near-pure green land, pure-blue water,
                // and neutral white cloud. Tolerances allow minor PNG colour variation.
                if ($g > 150 && $g > ($r * 2) && $g > ($b * 2)) {
                    [$r, $g, $b] = [76, 145, 91]; // muted land green
                } elseif ($b > 150 && $b > ($r * 2) && $b > ($g * 2)) {
                    [$r, $g, $b] = [7, 24, 52]; // deep navy sea
                } else {
                    // Every remaining opaque mask pixel is cloud. The source
                    // sometimes encodes cloud as black/dark pixels, so treating
                    // only white as cloud leaves those pixels black on the map.
                    $useSatelliteColour = false;
                    if ($satellite !== false) {
                        $satelliteRgba = imagecolorsforindex($satellite, imagecolorat($satellite, $px, $py));
                        // GD alpha 127 is fully transparent. Transparent RGB values
                        // are often stored as black and must never become opaque clouds.
                        $satelliteBrightness = (int)round(
                            0.2126 * $satelliteRgba['red'] +
                            0.7152 * $satelliteRgba['green'] +
                            0.0722 * $satelliteRgba['blue']
                        );
                        $useSatelliteColour = $satelliteRgba['alpha'] < 127 && $satelliteBrightness >= 18;
                    }
                    if ($useSatelliteColour) {
                        $r = $satelliteRgba['red'];
                        $g = $satelliteRgba['green'];
                        $b = $satelliteRgba['blue'];
                    } else {
                        // If satellite colour is unavailable (or the pixel is on
                        // the dark night side), keep a soft white cloud mask rather
                        // than painting an opaque white tile over the basemap.
                        [$r, $g, $b] = [255, 255, 255];
                        $a = 58; // GD alpha 58 ~= 54% opacity; basemap remains visible.
                    }
                    if ($useSatelliteColour) $a = 0; // Real satellite RGB stays fully opaque in the tile.
                }
            }
            $color = imagecolorallocatealpha($target, $r, $g, $b, $a);
            imagesetpixel($target, $px, $py, $color);
        }
    }
    ob_start();
    imagepng($target);
    $result = ob_get_clean();
    imagedestroy($source);
    if ($satellite !== false) imagedestroy($satellite);
    imagedestroy($target);
    return is_string($result) && substr($result, 0, 8) === "\x89PNG\r\n\x1a\n" ? $result : null;
};

// Fetch Natural Colour Enhanced RGB on the exact same Web Mercator tile bounds
// as the cloud mask. Failure leaves the established white-mask fallback intact.
$fetchCloudSatellitePng = static function (string $time, int $z, int $x, int $y): ?string {
    $world = 20037508.342789244;
    $count = 1 << $z;
    $span = (2.0 * $world) / $count;
    $minX = -$world + $x * $span;
    $maxX = $minX + $span;
    $maxY = $world - $y * $span;
    $minY = $maxY - $span;
    $params = [
        'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
        'layers' => 'msg_fes:rgb_naturalenhncd', 'styles' => '', 'format' => 'image/png',
        'transparent' => 'true', 'width' => '256', 'height' => '256',
        'crs' => 'EPSG:3857',
        'bbox' => implode(',', array_map(static fn(float $v): string => sprintf('%.3f', $v), [$minX, $minY, $maxX, $maxY])),
        'time' => $time,
    ];
    $url = 'https://view.eumetsat.int/geoserver/ows?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Accept: image/png'],
        CURLOPT_USERAGENT => 'GaugeIQ-WeatherMap/1.0',
    ]);
    $png = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if (!is_string($png) || $status !== 200 || stripos($type, 'image/png') === false ||
        substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    return $png;
};

$activeFrameTimesByRegion = [];
$activePreparedMarkers = [];

foreach ($locations as $locationId) {
    // Reuse the exact authoritative server-side timestamp selection used by
    // the public API. Buffer its JSON response instead of making an HTTP loopback.
    $oldGet = $_GET;
    $_GET = ['location_id' => $locationId];
    ob_start();
    try {
        require __DIR__ . '/../public/api/weather-map-frames.php';
        $json = (string)ob_get_contents();
    } finally {
        ob_end_clean();
        $_GET = $oldGet;
    }
    $schedule = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($schedule['frames'] ?? null) || count($schedule['frames']) !== 4) {
        $reason = is_array($schedule) ? trim((string)($schedule['error'] ?? '')) : '';
        throw new RuntimeException('The EUMETSAT API did not return four observed frames for Location ' . $locationId . '.' . ($reason !== '' ? ' ' . $reason : ''));
    }
    $diagnostics = is_array($schedule['diagnostics'] ?? null) ? $schedule['diagnostics'] : [];
    $latestByLayer = is_array($diagnostics['latestByLayer'] ?? null) ? $diagnostics['latestByLayer'] : [];
    $prefetchDiagnostics[$locationId] = [
        'latestByLayer' => $latestByLayer,
        'latestCommon' => $diagnostics['latestCommon'] ?? null,
        'latestCommonAgeMinutes' => $diagnostics['latestCommonAgeMinutes'] ?? null,
        'selectedFrames' => array_values(array_map(static fn(array $f): string => (string)($f['time'] ?? ''), $schedule['frames'])),
    ];
    $writePrefetchStatus([
        'status' => 'running', 'started_at' => $prefetchStartedAt,
        'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
        'diagnostics' => $prefetchDiagnostics,
    ]);
    printf(
        "EUMETSAT catalogue Location %s: cloud latest %s; precipitation latest %s; latest common %s (%s min old).\\n",
        $locationId,
        (string)($latestByLayer['msg_fes:clm'] ?? 'unknown'),
        (string)($latestByLayer['msg_fes:h60b'] ?? 'unknown'),
        (string)($diagnostics['latestCommon'] ?? 'unknown'),
        (string)($diagnostics['latestCommonAgeMinutes'] ?? 'unknown')
    );
    foreach ($schedule['frames'] as $scheduledFrame) {
        printf("EUMETSAT selected frame Location %s: %s\\n", $locationId, (string)($scheduledFrame['time'] ?? 'unknown'));
    }
    $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId);
    [$west, $south, $east, $north] = $bounds;
    $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));

    // Record the exact rectangular bounds and the XYZ tile footprint used by
    // this run. Counts mirror the same Web Mercator range calculations below.
    $tileCoverage = [];
    $tilesPerFramePerLayer = 0;
    for ($z = 0; $z <= 4; $z++) {
        $count = 1 << $z;
        $tileX = static fn(float $lon): int => max(0, min($count - 1, (int)floor(($lon + 180.0) / 360.0 * $count)));
        $tileY = static function (float $lat) use ($count): int {
            $lat = max(-85.05112878, min(85.05112878, $lat));
            return max(0, min($count - 1, (int)floor((1.0 - asinh(tan(deg2rad($lat))) / M_PI) / 2.0 * $count)));
        };
        $xMin = $tileX($west); $xMax = $tileX($east);
        $yMin = $tileY($north); $yMax = $tileY($south);
        $tileCount = ($xMax - $xMin + 1) * ($yMax - $yMin + 1);
        $tilesPerFramePerLayer += $tileCount;
        $tileCoverage[] = [
            'zoom' => $z, 'xMin' => $xMin, 'xMax' => $xMax,
            'yMin' => $yMin, 'yMax' => $yMax, 'tileCount' => $tileCount,
        ];
    }
    $prefetchDiagnostics[$locationId]['regionBounds'] = [
        'west' => $west, 'south' => $south, 'east' => $east, 'north' => $north,
    ];
    $prefetchDiagnostics[$locationId]['tileCoverage'] = [
        'zoomLevels' => $tileCoverage,
        'tilesPerFramePerLayer' => $tilesPerFramePerLayer,
        'layersPerFrame' => 2,
        'frames' => count($schedule['frames']),
        'maximumTilesForFourFrames' => $tilesPerFramePerLayer * 2 * count($schedule['frames']),
    ];
    $writePrefetchStatus([
        'status' => 'running', 'started_at' => $prefetchStartedAt,
        'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
        'diagnostics' => $prefetchDiagnostics,
    ]);
    foreach ($schedule['frames'] as $activeFrame) {
        $activeTime = (string)($activeFrame['time'] ?? '');
        if ($activeTime !== '') {
            $activeFrameTimesByRegion[$regionHash][$activeTime] = true;
            $activePreparedMarkers[hash('sha256', $activeTime . '|' . $regionHash) . '.json'] = true;
        }
    }

    // Withdraw the entire published window before rebuilding it. The public
    // frames API requires all four markers, so clients can never observe a
    // partially rebuilt mixture of old and new frames.
    $preparedDir = $prefetchCacheRoot . '/prepared';
    if (!is_dir($preparedDir) && !mkdir($preparedDir, 0750, true) && !is_dir($preparedDir)) {
        throw new RuntimeException('Could not create EUMETSAT prepared-frame directory.');
    }
    foreach ($schedule['frames'] as $scheduledFrame) {
        $scheduledTime = (string)($scheduledFrame['time'] ?? '');
        if ($scheduledTime !== '') {
            $oldMarker = $preparedDir . '/' . hash('sha256', $scheduledTime . '|' . $regionHash) . '.json';
            if (is_file($oldMarker) && !@unlink($oldMarker)) {
                throw new RuntimeException('Could not withdraw the previous prepared-frame marker.');
            }
        }
    }

    $locationProgress = [
        'location' => (string)$locationId, 'frame' => '', 'layer' => '', 'zoom' => null,
        'tile' => '', 'stage' => 'starting', 'completed_tiles' => 0,
        'total_tiles' => $tilesPerFramePerLayer * 2 * count($schedule['frames']),
    ];
    $publishTileProgress();

    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $time) {
            throw new RuntimeException('Invalid observed frame timestamp.');
        }
        $preparedDir = $prefetchCacheRoot . '/prepared';
        $marker = $preparedDir . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
        // A marker can outlive missing or damaged tile files. Do not skip a frame
        // based on its marker; validate/reuse each PNG individually in the tile loop.
        $cloudSatelliteComplete = true;
        foreach (['precipitation' => 'msg_fes:h60b', 'cloud_cover' => 'msg_fes:clm'] as $variable => $layer) {
            // Zoom 0-4 covers the configured region with a bounded tile count.
            // MapLibre overzooms the prepared native tiles at higher display zooms.
            for ($z = 0; $z <= 4; $z++) {
                $count = 1 << $z;
                $tileX = static fn(float $lon): int => max(0, min($count - 1, (int)floor(($lon + 180.0) / 360.0 * $count)));
                $tileY = static function (float $lat) use ($count): int {
                    $lat = max(-85.05112878, min(85.05112878, $lat));
                    return max(0, min($count - 1, (int)floor((1.0 - asinh(tan(deg2rad($lat))) / M_PI) / 2.0 * $count)));
                };
                $xMin = $tileX($west); $xMax = $tileX($east);
                $yMin = $tileY($north); $yMax = $tileY($south);
                for ($x = $xMin; $x <= $xMax; $x++) {
                    for ($y = $yMin; $y <= $yMax; $y++) {
                        $locationProgress['frame'] = $time;
                        $locationProgress['layer'] = $variable;
                        $locationProgress['zoom'] = $z;
                        $locationProgress['tile'] = $z . '/' . $x . '/' . $y;
                        $locationProgress['stage'] = 'downloading';
                        $publishTileProgress();
                        $regionCacheRoot = $prefetchCacheRoot . '/' . $regionHash;
                        if (!is_dir($regionCacheRoot) && !mkdir($regionCacheRoot, 0750, true) && !is_dir($regionCacheRoot)) {
                            throw new RuntimeException('Could not create region-specific EUMETSAT cache directory.');
                        }
                        $directory = $regionCacheRoot . '/' . $date->format('YmdHi') . '/' . $variable . '/' . $z . '/' . $x;
                        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                            throw new RuntimeException('Could not create EUMETSAT tile cache directory.');
                        }
                        $path = $directory . '/' . $y . '.png';
                        $cloudColourMarker = $path . '.cloud-colour-v7';
                        if (is_file($path) && filesize($path) > 8 && file_get_contents($path, false, null, 0, 8) === "\x89PNG\r\n\x1a\n") {
                            if ($variable !== 'cloud_cover' || is_file($cloudColourMarker)) {
                                $locationProgress['completed_tiles']++;
                                $publishTileProgress();
                                continue;
                            }
                            // Upgrade already-cached cloud tiles once, without refetching them.
                            $cachedPng = file_get_contents($path);
                            $satellitePng = $fetchCloudSatellitePng($time, $z, $x, $y);
                            if ($satellitePng === null) $cloudSatelliteComplete = false;
                            $recoloured = is_string($cachedPng) ? $recolourCloudMask($cachedPng, $satellitePng) : null;
                            if ($recoloured !== null) {
                                $upgradeTmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($upgradeTmp, $recoloured, LOCK_EX) === strlen($recoloured) && rename($upgradeTmp, $path)) {
                                    if ($satellitePng !== null) file_put_contents($cloudColourMarker, 'v7', LOCK_EX);
                                } else {
                                    @unlink($upgradeTmp);
                                    throw new RuntimeException('Could not upgrade cached EUMETSAT cloud tile.');
                                }
                            } else {
                                throw new RuntimeException(
                                    'Cloud tile recolouring failed for ' . $time . ' tile ' .
                                    $z . '/' . $x . '/' . $y . '; refusing to publish a possibly black cloud frame.'
                                );
                            }
                            $locationProgress['completed_tiles']++;
                            $publishTileProgress();
                            continue;
                        }

                        $world = 20037508.342789244;
                        $span = (2.0 * $world) / $count;
                        $minX = -$world + $x * $span;
                        $maxX = $minX + $span;
                        $maxY = $world - $y * $span;
                        $minY = $maxY - $span;
                        $params = [
                            'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
                            'layers' => $layer, 'styles' => '', 'format' => 'image/png',
                            'transparent' => 'true', 'width' => '256', 'height' => '256',
                            'crs' => 'EPSG:3857',
                            'bbox' => implode(',', array_map(static fn(float $v): string => sprintf('%.3f', $v), [$minX, $minY, $maxX, $maxY])),
                            'time' => $time,
                        ];
                        $url = 'https://view.eumetsat.int/geoserver/ows?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
                        $ch = curl_init($url);
                        curl_setopt_array($ch, [
                            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
                            CURLOPT_HTTPHEADER => ['Accept: image/png'],
                            CURLOPT_USERAGENT => 'GaugeIQ-WeatherMap/1.0',
                        ]);
                        $png = curl_exec($ch);
                        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                        $error = curl_error($ch);
                        curl_close($ch);
                        if (!is_string($png) || $status !== 200 || stripos($type, 'image/png') === false ||
                            substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                            throw new RuntimeException('EUMETSAT prefetch failed for ' . $variable . ' tile ' . $z . '/' . $x . '/' . $y .
                                ' (HTTP ' . $status . '): ' . $error);
                        }
                        if ($variable === 'cloud_cover') {
                            $satellitePng = $fetchCloudSatellitePng($time, $z, $x, $y);
                            $recoloured = $recolourCloudMask($png, $satellitePng);
                            if ($recoloured === null) {
                                throw new RuntimeException(
                                    'Cloud tile recolouring failed for ' . $time . ' tile ' .
                                    $z . '/' . $x . '/' . $y . '; refusing to store an unprocessed cloud mask.'
                                );
                            }
                            $png = $recoloured;
                            if ($satellitePng === null) {
                                $cloudSatelliteComplete = false;
                                error_log('GaugeIQ Natural Colour Enhanced RGB unavailable for ' . $time . ' tile ' . $z . '/' . $x . '/' . $y . '; retaining white cloud-mask fallback.');
                            }
                        }
                        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
                        if (file_put_contents($tmp, $png, LOCK_EX) !== strlen($png) || !rename($tmp, $path)) {
                            @unlink($tmp);
                            throw new RuntimeException('Could not atomically store EUMETSAT observation tile.');
                        }
                        if ($variable === 'cloud_cover' && function_exists('imagecreatefromstring') &&
                            $recoloured !== null && $satellitePng !== null) {
                            file_put_contents($cloudColourMarker, 'v7', LOCK_EX);
                        }
                        $locationProgress['completed_tiles']++;
                        $publishTileProgress();
                    }
                }
            }
        }
        // Verify every expected tile on disk before publishing this frame's marker.
        // This makes the marker a reliable promise that the complete footprint exists.
        foreach (['precipitation', 'cloud_cover'] as $verifyVariable) {
            foreach ($tileCoverage as $coverage) {
                $verifyZoom = (int)$coverage['zoom'];
                for ($verifyX = (int)$coverage['xMin']; $verifyX <= (int)$coverage['xMax']; $verifyX++) {
                    for ($verifyY = (int)$coverage['yMin']; $verifyY <= (int)$coverage['yMax']; $verifyY++) {
                        $verifyPath = $prefetchCacheRoot . '/' . $regionHash . '/' . $date->format('YmdHi') .
                            '/' . $verifyVariable . '/' . $verifyZoom . '/' . $verifyX . '/' . $verifyY . '.png';
                        $signature = is_file($verifyPath) && (int)(filesize($verifyPath) ?: 0) > 8
                            ? file_get_contents($verifyPath, false, null, 0, 8)
                            : false;
                        if ($signature !== "\x89PNG\r\n\x1a\n") {
                            throw new RuntimeException('Cannot publish observed frame ' . $time .
                                ': missing or invalid ' . $verifyVariable . ' tile ' .
                                $verifyZoom . '/' . $verifyX . '/' . $verifyY . '.');
                        }
                    }
                }
            }
        }

        $preparedDir = $prefetchCacheRoot . '/prepared';
        if (!is_dir($preparedDir) && !mkdir($preparedDir, 0750, true) && !is_dir($preparedDir)) {
            throw new RuntimeException('Could not create EUMETSAT prepared-frame directory.');
        }
        $marker = $preparedDir . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
        $locationProgress['stage'] = 'publishing frame';
        $locationProgress['frame'] = $time;
        $publishTileProgress();
        $markerData = ['time' => $time, 'bounds' => $bounds, 'preparedAt' => gmdate('c'), 'maxZoom' => 4, 'cloudStyleVersion' => $cloudSatelliteComplete ? 7 : 5];
        $tmp = $marker . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $encoded = json_encode($markerData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $encoded, LOCK_EX) !== strlen($encoded) || !rename($tmp, $marker)) {
            @unlink($tmp);
            throw new RuntimeException('Could not publish EUMETSAT prepared-frame marker.');
        }
        printf("EUMETSAT frame prepared: Location %s, %s\n", $locationId, $time);
        $locationProgress['stage'] = 'frame ready';
        $publishTileProgress();
    }

    // Do not report a successful run unless all four selected frame markers
    // are present and match this location's exact bounds.
    $verifiedPreparedFrames = [];
    foreach ($schedule['frames'] as $verifiedFrame) {
        $verifiedTime = (string)($verifiedFrame['time'] ?? '');
        $verifiedMarker = $preparedDir . '/' . hash('sha256', $verifiedTime . '|' . $regionHash) . '.json';
        $verifiedData = is_file($verifiedMarker)
            ? json_decode((string)file_get_contents($verifiedMarker), true)
            : null;
        if (!is_array($verifiedData) ||
            ($verifiedData['time'] ?? null) !== $verifiedTime ||
            ($verifiedData['bounds'] ?? null) !== $bounds ||
            (int)($verifiedData['maxZoom'] ?? 0) !== 4) {
            throw new RuntimeException('Location ' . $locationId . ' is missing a valid prepared marker for observed frame ' . $verifiedTime . '.');
        }
        $verifiedPreparedFrames[] = $verifiedTime;
    }
    $prefetchDiagnostics[$locationId]['preparedFrameCount'] = count($verifiedPreparedFrames);
    $prefetchDiagnostics[$locationId]['verifiedPreparedFrames'] = $verifiedPreparedFrames;
    $locationProgress['completed_frames'] = count($verifiedPreparedFrames);
    $locationProgress['stage'] = 'verified 4 of 4 frames';
    $publishTileProgress();
}

// Keep a rolling set of exactly four published satellite observations per
// configured location. New frames are fully written and their prepared markers
// published above before any older frame is removed. If preparation fails, this
// cleanup is never reached and the previous four-frame set remains available.
$cacheIterator = new DirectoryIterator($prefetchCacheRoot);
foreach ($cacheIterator as $regionEntry) {
    if ($regionEntry->isDot() || !$regionEntry->isDir() || !preg_match('/^[a-f0-9]{64}$/', $regionEntry->getFilename())) continue;
    $regionHash = $regionEntry->getFilename();
    foreach (new DirectoryIterator($regionEntry->getPathname()) as $frameEntry) {
        if ($frameEntry->isDot() || !$frameEntry->isDir() || !preg_match('/^\\d{12}$/', $frameEntry->getFilename())) continue;
        $frameDate = DateTimeImmutable::createFromFormat('!YmdHi', $frameEntry->getFilename(), new DateTimeZone('UTC'));
        $frameTime = $frameDate ? $frameDate->format('Y-m-d\\TH:i:s\\Z') : '';
        if ($frameTime !== '' && isset($activeFrameTimesByRegion[$regionHash][$frameTime])) continue;
        $directoryIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($frameEntry->getPathname(), FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($directoryIterator as $cachedEntry) {
            if ($cachedEntry->isDir()) @rmdir($cachedEntry->getPathname());
            else @unlink($cachedEntry->getPathname());
        }
        @rmdir($frameEntry->getPathname());
    }
    @rmdir($regionEntry->getPathname());
}
// Remove legacy unscoped frame folders after the first successful region-scoped run.
foreach (new DirectoryIterator($prefetchCacheRoot) as $legacyEntry) {
    if ($legacyEntry->isDot() || !$legacyEntry->isDir() || !preg_match('/^\\d{12}$/', $legacyEntry->getFilename())) continue;
    $directoryIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($legacyEntry->getPathname(), FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($directoryIterator as $cachedEntry) {
        if ($cachedEntry->isDir()) @rmdir($cachedEntry->getPathname());
        else @unlink($cachedEntry->getPathname());
    }
    @rmdir($legacyEntry->getPathname());
}

$preparedDir = $prefetchCacheRoot . '/prepared';
if (is_dir($preparedDir)) {
    foreach (new DirectoryIterator($preparedDir) as $markerEntry) {
        if ($markerEntry->isDot() || !$markerEntry->isFile() || $markerEntry->getExtension() !== 'json') continue;
        if (!isset($activePreparedMarkers[$markerEntry->getFilename()])) @unlink($markerEntry->getPathname());
    }
}

$writePrefetchStatus([
    'status' => 'complete',
    'started_at' => $prefetchStartedAt,
    'finished_at' => gmdate('c'),
    'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
    'diagnostics' => $prefetchDiagnostics,
    'progress' => $locationProgress,
]);
