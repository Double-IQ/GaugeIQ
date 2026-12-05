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

// Import a fully uploaded midpoint package before the ordinary cache rotates
// its four source observations. The importer switches the seven-frame pointer
// only after all source and synthetic tiles have been copied and verified.
require_once __DIR__ . '/import-eumetsat-midpoints.php';
try {
    gaugeiqImportEumetsatMidpoints($config, $pdo);
} catch (Throwable $midpointImportError) {
    error_log('GaugeIQ midpoint package import deferred: ' . $midpointImportError->getMessage());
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
$recolourPrecipitation = static function (string $png): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) return null;
    $im = @imagecreatefromstring($png);
    if ($im === false) return null;
    $w = imagesx($im); $h = imagesy($im);
    $anchors = [
        [0, [255,255,204]], [2, [199,233,180]], [5, [127,205,187]],
        [10, [65,182,196]], [15, [29,145,192]], [20, [34,94,168]],
        [30, [37,52,148]], [50, [8,29,88]],
    ];
    $colours = [[0,229,255],[166,255,0],[255,140,0],[255,208,0],[255,48,48]];
    $out = imagecreatetruecolor($w, $h);
    imagealphablending($out, false); imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    for ($y=0; $y<$h; $y++) for ($x=0; $x<$w; $x++) {
        $p = imagecolorsforindex($im, imagecolorat($im, $x, $y));
        $a = (int)$p['alpha']; if ($a >= 127) continue;
        $rgb = [(float)$p['red'],(float)$p['green'],(float)$p['blue']];
        $best = INF; $rate = 0.0;
        for ($i=0; $i<count($anchors)-1; $i++) {
            [$v0,$c0] = $anchors[$i]; [$v1,$c1] = $anchors[$i+1];
            $d = [$c1[0]-$c0[0],$c1[1]-$c0[1],$c1[2]-$c0[2]];
            $den = $d[0]*$d[0]+$d[1]*$d[1]+$d[2]*$d[2];
            $t = $den ? (($rgb[0]-$c0[0])*$d[0]+($rgb[1]-$c0[1])*$d[1]+($rgb[2]-$c0[2])*$d[2])/$den : 0;
            $t = max(0,min(1,$t));
            $q = [$c0[0]+$t*$d[0],$c0[1]+$t*$d[1],$c0[2]+$t*$d[2]];
            $e = ($rgb[0]-$q[0])**2+($rgb[1]-$q[1])**2+($rgb[2]-$q[2])**2;
            if ($e<$best) { $best=$e; $rate=$v0+$t*($v1-$v0); }
        }
        $k = $rate<=1 ? 0 : ($rate<=2 ? 1 : ($rate<=5 ? 2 : ($rate<=10 ? 3 : 4)));
        [$r,$g,$b] = $colours[$k];
        imagesetpixel($out,$x,$y,imagecolorallocatealpha($out,$r,$g,$b,$a));
    }
    ob_start(); imagepng($out); $result=ob_get_clean();
    imagedestroy($im); imagedestroy($out);
    return is_string($result) ? $result : null;
};

// Build a cloud-only overlay from the EUMETSAT classification mask and
// Natural Colour Enhanced RGB. Clear land and sea are both fully transparent;
// cloud pixels retain their real satellite RGB and share one opacity control.
$recolourCloudMask = static function (string $png, ?string $satellitePng, string $time, int $z, int $tileX, int $tileY): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng') || !is_string($satellitePng)) return null;
    $source = @imagecreatefromstring($png);
    $satellite = @imagecreatefromstring($satellitePng);
    if ($source === false || $satellite === false) {
        if ($source !== false) imagedestroy($source);
        if ($satellite !== false) imagedestroy($satellite);
        return null;
    }
    $width = imagesx($source);
    $height = imagesy($source);
    if (imagesx($satellite) !== $width || imagesy($satellite) !== $height) {
        imagedestroy($source);
        imagedestroy($satellite);
        return null;
    }
    $target = imagecreatetruecolor($width, $height);
    imagealphablending($target, false);
    imagesavealpha($target, true);
    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
    imagefill($target, 0, 0, $transparent);
    // Calculate the solar position for each cloud pixel. The gradual twilight
    // transition avoids a hard day/night seam across the satellite image.
    $frameTimestamp = strtotime($time);
    if ($frameTimestamp === false) {
        imagedestroy($source); imagedestroy($satellite); imagedestroy($target);
        return null;
    }
    $utc = getdate($frameTimestamp);
    $dayOfYear = (int)$utc['yday'] + 1;
    $utcHour = (int)$utc['hours'] + ((int)$utc['minutes'] / 60.0) + ((int)$utc['seconds'] / 3600.0);
    $gamma = (2.0 * M_PI / 365.0) * ($dayOfYear - 1 + (($utcHour - 12.0) / 24.0));
    $eqTime = 229.18 * (0.000075 + 0.001868 * cos($gamma) - 0.032077 * sin($gamma)
        - 0.014615 * cos(2.0 * $gamma) - 0.040849 * sin(2.0 * $gamma));
    $declination = 0.006918 - 0.399912 * cos($gamma) + 0.070257 * sin($gamma)
        - 0.006758 * cos(2.0 * $gamma) + 0.000907 * sin(2.0 * $gamma)
        - 0.002697 * cos(3.0 * $gamma) + 0.00148 * sin(3.0 * $gamma);
    $world = 20037508.342789244;
    $tileCount = 1 << $z;
    $tileSpan = (2.0 * $world) / $tileCount;
    $tileWest = -$world + $tileX * $tileSpan;
    $tileNorth = $world - $tileY * $tileSpan;
    for ($py = 0; $py < $height; $py++) {
        $mercatorY = $tileNorth - (($py + 0.5) / $height) * $tileSpan;
        $latitude = rad2deg(atan(sinh($mercatorY / 6378137.0)));
        $latRad = deg2rad($latitude);
        for ($px = 0; $px < $width; $px++) {
            $mask = imagecolorsforindex($source, imagecolorat($source, $px, $py));
            if ($mask['alpha'] >= 127) continue;
            $r = $mask['red']; $g = $mask['green']; $b = $mask['blue'];
            // EUMETSAT clear-land and clear-water classes are green and blue.
            // Leave both transparent so the basemap has identical visibility
            // beneath the cloud layer regardless of whether it is land or sea.
            $isLegacyRecolouredLand = abs($r - 76) <= 3 && abs($g - 145) <= 3 && abs($b - 91) <= 3;
            $isLegacyRecolouredWater = abs($r - 7) <= 3 && abs($g - 24) <= 3 && abs($b - 52) <= 3;
            $isClearLand = ($g > 150 && $g > ($r * 2) && $g > ($b * 2)) || $isLegacyRecolouredLand;
            $isClearWater = ($b > 150 && $b > ($r * 2) && $b > ($g * 2)) || $isLegacyRecolouredWater;
            // Preserve the original satellite basemap in clear land and water
            // areas; only actual cloud pixels are written into the overlay.
            if ($isClearLand || $isClearWater) continue;

            // All remaining valid mask pixels are cloud. Keep the satellite RGB
            // even on the night side; brightness is image detail, not validity.
            $sat = imagecolorsforindex($satellite, imagecolorat($satellite, $px, $py));
            // Keep the mask-classified cloud even when the RGB product marks its
            // night-side sample transparent. Its RGB channels still carry useful
            // dark detail on some frames; the night lift below makes it visible.
            // The cloud mask remains authoritative for whether this is a cloud.

            $longitude = rad2deg(($tileWest + (($px + 0.5) / $width) * $tileSpan) / 6378137.0);
            $solarMinutes = fmod($utcHour * 60.0 + $eqTime + (4.0 * $longitude), 1440.0);
            if ($solarMinutes < 0.0) $solarMinutes += 1440.0;
            $hourAngle = deg2rad(($solarMinutes / 4.0) - 180.0);
            $cosZenith = sin($latRad) * sin($declination)
                + cos($latRad) * cos($declination) * cos($hourAngle);
            $solarElevation = 90.0 - rad2deg(acos(max(-1.0, min(1.0, $cosZenith))));

            // Full neutral-grey treatment below civil twilight, fading smoothly
            // back to the untouched natural-colour RGB by +8 degrees elevation.
            $nightBlend = max(0.0, min(1.0, (8.0 - $solarElevation) / 14.0));
            $red = (float)$sat['red'];
            $green = (float)$sat['green'];
            $blue = (float)$sat['blue'];
            if ($nightBlend > 0.0) {
                $luma = 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
                // Lift very dark cloud pixels to a visible grey while retaining
                // luminance differences that preserve cloud texture.
                $nightGrey = max(78.0, min(210.0, ($luma * 0.82) + 28.0));
                $red = ($red * (1.0 - $nightBlend)) + ($nightGrey * $nightBlend);
                $green = ($green * (1.0 - $nightBlend)) + ($nightGrey * $nightBlend);
                $blue = ($blue * (1.0 - $nightBlend)) + ($nightGrey * $nightBlend);
            }
            $color = imagecolorallocatealpha(
                $target,
                (int)round(max(0.0, min(255.0, $red))),
                (int)round(max(0.0, min(255.0, $green))),
                (int)round(max(0.0, min(255.0, $blue))),
                0 // Uniform pixel opacity; the map's cloud-opacity setting controls blending.
            );
            imagesetpixel($target, $px, $py, $color);
        }
    }
    ob_start();
    imagepng($target);
    $result = ob_get_clean();
    imagedestroy($source);
    imagedestroy($satellite);
    imagedestroy($target);
    return is_string($result) && substr($result, 0, 8) === "\x89PNG\r\n\x1a\n" ? $result : null;
};

// Fetch Natural Colour Enhanced RGB on the exact same Web Mercator tile bounds
// as the cloud mask. A missing RGB tile is a preparation failure, never a fake mask.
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
        throw new RuntimeException('The EUMETSAT API did not return four genuine observed frames for Location ' . $locationId . '.' . ($reason !== '' ? ' ' . $reason : ''));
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
    $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId, $config);
    [$west, $south, $east, $north] = $bounds;
    $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));

    // Record the exact rectangular bounds and the XYZ tile footprint used by
    // this run. Counts mirror the same Web Mercator range calculations below.
    $tileCoverage = [];
    $tilesPerFramePerLayer = 0;
    for ($z = 2; $z <= 4; $z++) {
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
    $activeAnimationPointerPath = $prefetchCacheRoot . '/prepared/active-animation-' . $regionHash . '.json';
    $activeAnimationPointer = is_file($activeAnimationPointerPath)
        ? json_decode((string)file_get_contents($activeAnimationPointerPath), true)
        : null;
    $activeAnimationGeneration = (string)($activeAnimationPointer['generation'] ?? '');
    $activeAnimationManifestPath = preg_match('/^[a-f0-9]{24}$/', $activeAnimationGeneration) === 1
        ? $prefetchCacheRoot . '/prepared/animation-' . $regionHash . '-' . $activeAnimationGeneration . '.json'
        : '';
    $activeAnimationManifest = $activeAnimationManifestPath !== '' && is_file($activeAnimationManifestPath)
        ? json_decode((string)file_get_contents($activeAnimationManifestPath), true)
        : null;
    $publishedAnimationFrameCount = is_array($activeAnimationManifest['frames'] ?? null)
        ? count($activeAnimationManifest['frames'])
        : 0;
    $prefetchDiagnostics[$locationId]['regionBounds'] = [
        'west' => $west, 'south' => $south, 'east' => $east, 'north' => $north,
    ];
    $prefetchDiagnostics[$locationId]['tileCoverage'] = [
        'zoomLevels' => $tileCoverage,
        'tilesPerFramePerLayer' => $tilesPerFramePerLayer,
        'layersPerFrame' => 2,
        'frames' => count($schedule['frames']),
        'sourceObservations' => 4,
        'interpolatedFrames' => $publishedAnimationFrameCount === 7 ? 3 : 0,
        'publishedAnimationFrames' => $publishedAnimationFrameCount,
        'maximumTilesForFourObservedFrames' => $tilesPerFramePerLayer * 2 * count($schedule['frames']),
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

    // Keep the currently published markers visible while rebuilding. Each
    // replacement marker is atomically published only after every tile for
    // that frame has been verified. If preparation fails, the previous
    // complete animation remains available to public clients.
    $preparedDir = $prefetchCacheRoot . '/prepared';
    if (!is_dir($preparedDir) && !mkdir($preparedDir, 0750, true) && !is_dir($preparedDir)) {
        throw new RuntimeException('Could not create EUMETSAT prepared-frame directory.');
    }
    $previousFrameMarkers = [];
    foreach ($schedule['frames'] as $scheduledFrame) {
        $scheduledTime = (string)($scheduledFrame['time'] ?? '');
        if ($scheduledTime === '') continue;
        $oldMarker = $preparedDir . '/' . hash('sha256', $scheduledTime . '|' . $regionHash) . '.json';
        if (!is_file($oldMarker)) continue;
        $oldMarkerContents = file_get_contents($oldMarker);
        $oldMarkerData = is_string($oldMarkerContents) ? json_decode($oldMarkerContents, true) : null;
        if (is_array($oldMarkerData)) $previousFrameMarkers[$scheduledTime] = $oldMarkerData;
    }

    $locationProgress = [
        'location' => (string)$locationId, 'frame' => '', 'layer' => '', 'zoom' => null,
        'tile' => '', 'stage' => 'starting', 'completed_tiles' => 0,
        'total_tiles' => $tilesPerFramePerLayer * 2 * 4, // four genuine observations across two layers
    ];
    $publishTileProgress();

    $verifiedEndpointFrames = [];
    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $frameContentChanged = false;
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
            // Zoom 2-4 matches the supported weather-map display range.
            // MapLibre overzooms the prepared native tiles at higher display zooms.
            for ($z = 2; $z <= 4; $z++) {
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
                        $cloudColourMarker = $path . '.cloud-colour-v11';
                        $precipitationColourMarker = $path . '.precip-colour-v1';
                        if (is_file($path) && filesize($path) > 8 && file_get_contents($path, false, null, 0, 8) === "\x89PNG\r\n\x1a\n") {
                            if (($variable !== 'cloud_cover' || is_file($cloudColourMarker)) &&
                                ($variable !== 'precipitation' || is_file($precipitationColourMarker))) {
                                $locationProgress['completed_tiles']++;
                                $publishTileProgress();
                                continue;
                            }
                            $cachedPng = file_get_contents($path);
                            if ($variable === 'precipitation' && !is_file($precipitationColourMarker)) {
                                $recoloured = is_string($cachedPng) ? $recolourPrecipitation($cachedPng) : null;
                                if ($recoloured === null) throw new RuntimeException('H60B precipitation recolouring failed for cached tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
                                $upgradeTmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($upgradeTmp, $recoloured, LOCK_EX) !== strlen($recoloured) || !rename($upgradeTmp, $path)) {
                                    @unlink($upgradeTmp);
                                    throw new RuntimeException('Could not upgrade cached H60B precipitation tile.');
                                }
                                file_put_contents($precipitationColourMarker, 'v1', LOCK_EX);
                                $frameContentChanged = true;
                                $locationProgress['completed_tiles']++;
                                $publishTileProgress();
                                continue;
                            }
                            // Upgrade already-cached cloud tiles once, without refetching them.
                            $satellitePng = $fetchCloudSatellitePng($time, $z, $x, $y);
                            if ($satellitePng === null) {
                                $cloudSatelliteComplete = false;
                                throw new RuntimeException('Natural Colour Enhanced RGB unavailable while rebuilding cloud tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
                            }
                            $recoloured = is_string($cachedPng) ? $recolourCloudMask($cachedPng, $satellitePng, $time, $z, $x, $y) : null;
                            if ($recoloured !== null) {
                                $upgradeTmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($upgradeTmp, $recoloured, LOCK_EX) === strlen($recoloured) && rename($upgradeTmp, $path)) {
                                    $frameContentChanged = true;
                                    if ($satellitePng !== null) file_put_contents($cloudColourMarker, 'v11', LOCK_EX);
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
                        $isPng = is_string($png) && substr($png, 0, 8) === "\x89PNG\r\n\x1a\n";
                        if (!is_string($png) || $status !== 200 || stripos($type, 'image/png') === false || !$isPng) {
                            // GeoServer can return an XML/HTML exception document with HTTP 200.
                            // Capture a short sanitised sample so Admin diagnostics explain the rejection.
                            $sample = is_string($png) ? substr($png, 0, 1200) : '';
                            $sample = trim(html_entity_decode(strip_tags($sample), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                            $sample = preg_replace('/\\s+/', ' ', $sample) ?? '';
                            if (strlen($sample) > 220) $sample = substr($sample, 0, 220) . '…';
                            $signature = is_string($png) ? bin2hex(substr($png, 0, 8)) : 'no-body';
                            throw new RuntimeException(
                                'EUMETSAT prefetch rejected ' . $variable . ' tile ' . $z . '/' . $x . '/' . $y .
                                ' (HTTP ' . $status . ', content-type ' . ($type !== '' ? $type : 'unknown') .
                                ', bytes ' . (is_string($png) ? strlen($png) : 0) .
                                ', PNG signature ' . $signature . ')' .
                                ($error !== '' ? '; cURL: ' . $error : '') .
                                ($sample !== '' ? '; response: ' . $sample : '')
                            );
                        }
                        if ($variable === 'precipitation') {
                            $recoloured = $recolourPrecipitation($png);
                            if ($recoloured === null) throw new RuntimeException('H60B precipitation recolouring failed for downloaded tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
                            $png = $recoloured;
                        } elseif ($variable === 'cloud_cover') {
                            $satellitePng = $fetchCloudSatellitePng($time, $z, $x, $y);
                            $recoloured = $recolourCloudMask($png, $satellitePng, $time, $z, $x, $y);
                            if ($recoloured === null) {
                                throw new RuntimeException(
                                    'Cloud tile recolouring failed for ' . $time . ' tile ' .
                                    $z . '/' . $x . '/' . $y . '; refusing to store an unprocessed cloud mask.'
                                );
                            }
                            $png = $recoloured;
                            if ($satellitePng === null) {
                                $cloudSatelliteComplete = false;
                                throw new RuntimeException('Natural Colour Enhanced RGB unavailable for cloud tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '; refusing to publish an artificial cloud mask.');
                            }
                        }
                        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
                        if (file_put_contents($tmp, $png, LOCK_EX) !== strlen($png) || !rename($tmp, $path)) {
                            @unlink($tmp);
                            throw new RuntimeException('Could not atomically store EUMETSAT observation tile.');
                        }
                        $frameContentChanged = true;
                        if ($variable === 'precipitation') {
                            file_put_contents($precipitationColourMarker, 'v1', LOCK_EX);
                        } elseif ($variable === 'cloud_cover' && function_exists('imagecreatefromstring') &&
                            $recoloured !== null && $satellitePng !== null) {
                            file_put_contents($cloudColourMarker, 'v11', LOCK_EX);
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
        $cloudStyleVersion = $cloudSatelliteComplete ? 10 : 0;
        $previousMarker = $previousFrameMarkers[$time] ?? null;
        $previousMarkerMatches = is_array($previousMarker) &&
            ($previousMarker['time'] ?? '') === $time &&
            ($previousMarker['bounds'] ?? null) === $bounds &&
            (int)($previousMarker['minZoom'] ?? 0) === 2 &&
            (int)($previousMarker['maxZoom'] ?? 0) === 4 &&
            (int)($previousMarker['cloudStyleVersion'] ?? 0) === $cloudStyleVersion &&
            !empty($previousMarker['preparedAt']);
        $preparedAt = !$frameContentChanged && $previousMarkerMatches
            ? (string)$previousMarker['preparedAt']
            : gmdate('c');
        $markerData = [
            'time' => $time, 'bounds' => $bounds, 'preparedAt' => $preparedAt,
            'minZoom' => 2, 'maxZoom' => 4, 'cloudStyleVersion' => $cloudStyleVersion,
        ];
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

    // Do not report a successful run unless both selected endpoint markers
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
            (int)($verifiedData['minZoom'] ?? 0) !== 2 ||
            (int)($verifiedData['maxZoom'] ?? 0) !== 4) {
            throw new RuntimeException('Location ' . $locationId . ' is missing a valid prepared marker for observed frame ' . $verifiedTime . '.');
        }
        $verifiedPreparedFrames[] = $verifiedTime;
        $verifiedEndpointFrames[] = [
            'time' => $verifiedTime,
            'preparedAt' => (string)($verifiedData['preparedAt'] ?? ''),
        ];
    }
    $prefetchDiagnostics[$locationId]['preparedFrameCount'] = count($verifiedPreparedFrames);
    $prefetchDiagnostics[$locationId]['verifiedPreparedFrames'] = $verifiedPreparedFrames;

    // Build all three synthetic frames on this cPanel server. The worker reads
    // the already-prepared cloud cache and fetches only the four matching H60B
    // endpoint products directly from H-SAF. No GitHub runner or SFTP is involved.
    $chronologicalTimes = array_values(array_reverse($verifiedPreparedFrames));
    $sourcePreparedAt = array_values(array_map(static fn(array $item): string => (string)$item['preparedAt'], array_reverse($verifiedEndpointFrames)));
    $midpointJobsDir = $prefetchCacheRoot . '/midpoint-jobs';
    if (!is_dir($midpointJobsDir) && !mkdir($midpointJobsDir, 0750, true) && !is_dir($midpointJobsDir)) {
        throw new RuntimeException('Could not create the midpoint job request directory.');
    }
    $activePointerPath = $prefetchCacheRoot . '/prepared/active-animation-' . $regionHash . '.json';
    $activePointer = is_file($activePointerPath)
        ? json_decode((string)file_get_contents($activePointerPath), true)
        : null;
    $activeGeneration = (string)($activePointer['generation'] ?? '');
    $activeManifestPath = preg_match('/^[a-f0-9]{24}$/', $activeGeneration) === 1
        ? $prefetchCacheRoot . '/prepared/animation-' . $regionHash . '-' . $activeGeneration . '.json'
        : '';
    $activeManifest = $activeManifestPath !== '' && is_file($activeManifestPath)
        ? json_decode((string)file_get_contents($activeManifestPath), true)
        : null;
    $alreadyPublished = is_array($activeManifest) &&
        ($activeManifest['sourceObservations'] ?? null) === $chronologicalTimes &&
        ($activeManifest['sourcePreparedAt'] ?? null) === $sourcePreparedAt;
    if (!$alreadyPublished) {
        $midpointJobSeed = json_encode([
            'locationId' => (int)$locationId,
            'regionHash' => $regionHash,
            'bounds' => $bounds,
            'times' => $chronologicalTimes,
            'sourcePreparedAt' => $sourcePreparedAt,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $midpointJobId = substr(hash('sha256', $midpointJobSeed), 0, 32);
        $midpointRequest = [
            'schemaVersion' => 1,
            'jobId' => $midpointJobId,
            'locationId' => (int)$locationId,
            'regionHash' => $regionHash,
            'bounds' => $bounds,
            'minZoom' => 2,
            'maxZoom' => 4,
            'times' => $chronologicalTimes,
            'sourcePreparedAt' => $sourcePreparedAt,
            'createdAt' => gmdate('c'),
        ];
        $midpointRequestPath = $midpointJobsDir . '/location-' . (int)$locationId . '.json';
        $midpointRequestTmp = $midpointRequestPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $midpointRequestJson = json_encode($midpointRequest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($midpointRequestTmp, $midpointRequestJson, LOCK_EX) !== strlen($midpointRequestJson) ||
            !rename($midpointRequestTmp, $midpointRequestPath)) {
            @unlink($midpointRequestTmp);
            throw new RuntimeException('Could not publish the H60B midpoint job request.');
        }

        $python = (string)($config['weather_map_cache']['python_executable'] ?? '/usr/bin/python3');
        $pythonScript = dirname(__DIR__) . '/tools/h60b-inspect/run_midpoint_local.py';
        $ftpUser = (string)($config['hsaf_ftp']['user'] ?? '');
        $ftpPassword = (string)($config['hsaf_ftp']['password'] ?? '');
        if ($ftpUser === '' || $ftpPassword === '') {
            $prefetchDiagnostics[$locationId]['midpointStatus'] = 'waiting_for_server_ftp_credentials';
            $prefetchDiagnostics[$locationId]['midpointMessage'] = 'H-SAF FTP credentials are not configured in config/local.php.';
        } elseif (!function_exists('proc_open')) {
            $prefetchDiagnostics[$locationId]['midpointStatus'] = 'php_process_execution_unavailable';
            $prefetchDiagnostics[$locationId]['midpointMessage'] = 'PHP proc_open is disabled on this hosting account.';
        } elseif (!is_file($pythonScript) || !is_executable($python)) {
            $prefetchDiagnostics[$locationId]['midpointStatus'] = 'server_python_unavailable';
            $prefetchDiagnostics[$locationId]['midpointMessage'] = 'The configured Python executable or local midpoint worker is unavailable.';
        } else {
            $oldFtpUser = getenv('HSAF_FTP_USER');
            $oldFtpPassword = getenv('HSAF_FTP_PASSWORD');
            putenv('HSAF_FTP_USER=' . $ftpUser);
            putenv('HSAF_FTP_PASSWORD=' . $ftpPassword);
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open(
                [$python, $pythonScript, '--request', $midpointRequestPath, '--cache-root', $prefetchCacheRoot],
                $descriptors,
                $pipes,
                dirname(__DIR__)
            );
            if (is_resource($process)) {
                fclose($pipes[0]);
                $workerOutput = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $workerError = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                $workerExit = proc_close($process);
                if ($workerExit === 0) {
                    $prefetchDiagnostics[$locationId]['midpointStatus'] = 'generated_on_server';
                    $prefetchDiagnostics[$locationId]['midpointOutput'] = trim((string)$workerOutput);
                } else {
                    $prefetchDiagnostics[$locationId]['midpointStatus'] = 'generation_deferred';
                    $prefetchDiagnostics[$locationId]['midpointMessage'] = trim((string)$workerError) ?: ('Local midpoint worker exited with code ' . $workerExit . '.');
                    error_log('GaugeIQ local midpoint worker failed for Location ' . $locationId . ': ' . $prefetchDiagnostics[$locationId]['midpointMessage']);
                }
            } else {
                $prefetchDiagnostics[$locationId]['midpointStatus'] = 'worker_start_failed';
                $prefetchDiagnostics[$locationId]['midpointMessage'] = 'Could not start the local midpoint worker process.';
            }
            if ($oldFtpUser === false) putenv('HSAF_FTP_USER'); else putenv('HSAF_FTP_USER=' . $oldFtpUser);
            if ($oldFtpPassword === false) putenv('HSAF_FTP_PASSWORD'); else putenv('HSAF_FTP_PASSWORD=' . $oldFtpPassword);
        }

        // Import only a fully generated package. The importer validates the
        // four source generations and all seven complete frame footprints before
        // atomically switching the active animation pointer.
        try {
            gaugeiqImportEumetsatMidpoints($config, $pdo);
            $prefetchDiagnostics[$locationId]['publishedAnimationFrames'] = 7;
        } catch (Throwable $midpointImportError) {
            $prefetchDiagnostics[$locationId]['midpointStatus'] = 'import_deferred';
            $prefetchDiagnostics[$locationId]['midpointMessage'] = $midpointImportError->getMessage();
            error_log('GaugeIQ local midpoint import deferred: ' . $midpointImportError->getMessage());
        }
    } else {
        @unlink($midpointJobsDir . '/location-' . (int)$locationId . '.json');
        $prefetchDiagnostics[$locationId]['midpointStatus'] = 'already_current';
    }

    $locationProgress['completed_frames'] = count($verifiedPreparedFrames);
    $locationProgress['stage'] = 'verified ' . count($verifiedPreparedFrames) . ' of 4 observed frames';
    $locationProgress['completed_tiles'] = (int)$locationProgress['total_tiles'];
    $publishTileProgress();
}

// Keep the four genuine observed frames required by the map per
// configured location. New frames are fully written and their prepared markers
// published above before any older frame is removed. If preparation fails, this
// cleanup is never reached and the previous complete animation remains available.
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
        if ($markerEntry->isDot() || !$markerEntry->isFile() || $markerEntry->getExtension() !== 'json' ||
            str_starts_with($markerEntry->getFilename(), 'animation-')) continue;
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
