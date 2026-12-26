<?php
declare(strict_types=1);

/**
 * 30-minute server-side preparation of EUMETSAT observation tiles.
 * The browser-facing tile API is cache-only; this job is the only code path
 * that downloads observation imagery from EUMETSAT.
 */
// This trusted internal job is allowed to request the source schedule before its frames are prepared.
// The public API never defines this flag, so browser clients remain cache-marker gated.
if (!defined('GAUGEIQ_EUMETSAT_PREFETCH')) define('GAUGEIQ_EUMETSAT_PREFETCH', true);

$config = require __DIR__ . '/../config/local.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/WeatherMapRegionSettings.php';
require_once __DIR__ . '/../app/H60BNativeGrid.php';
require_once __DIR__ . '/../app/H60BNativeGridArchive.php';
require_once __DIR__ . '/../app/ObservedFrameTimeline.php';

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

// Prevent overlapping 30-minute runs from duplicating upstream requests or racing
// prepared-frame publication. Acquire this before touching shared status so a
// skipped overlapping run cannot overwrite the active run's progress or result.
$prefetchLock = fopen($prefetchCacheRoot . '/prefetch.lock', 'c');
if ($prefetchLock === false || !flock($prefetchLock, LOCK_EX | LOCK_NB)) {
    if (is_resource($prefetchLock)) fclose($prefetchLock);
    error_log('GaugeIQ EUMETSAT prefetch skipped: another run is still active.');
    echo "EUMETSAT_PREFETCH_SKIPPED_LOCK_BUSY\n";
    return;
}

// The home rain server publishes a small, authenticated timeline manifest
// after uploading only exact-match H60B archives. Validate its shape before it
// can influence the cloud animation; an absent/invalid manifest leaves the
// previous published animation available and retains the legacy acquisition
// fallback during migration.
$rainServerTimelinePath = $prefetchCacheRoot . '/prepared/rain-server-timeline.json';
$rainServerTimelineTimes = [];
$rainServerTimelineValid = false;
$rainServerTimelineContents = is_file($rainServerTimelinePath)
    ? file_get_contents($rainServerTimelinePath)
    : false;
$rainServerTimeline = is_string($rainServerTimelineContents)
    ? json_decode($rainServerTimelineContents, true)
    : null;
$rainServerFrames = is_array($rainServerTimeline['frames'] ?? null)
    ? $rainServerTimeline['frames']
    : [];
if ((int)($rainServerTimeline['intervalSeconds'] ?? 0) === 3600 &&
    count($rainServerFrames) >= 1 && count($rainServerFrames) <= 4) {
    $previousRainServerEpoch = null;
    $validRainServerFrames = true;
    foreach ($rainServerFrames as $rainServerFrame) {
        $rainServerTime = is_array($rainServerFrame) ? (string)($rainServerFrame['time'] ?? '') : '';
        $rainServerDate = DateTimeImmutable::createFromFormat(
            '!Y-m-d\\TH:i:s\\Z',
            $rainServerTime,
            new DateTimeZone('UTC')
        );
        if (!$rainServerDate ||
            $rainServerDate->format('Y-m-d\\TH:i:s\\Z') !== $rainServerTime) {
            $validRainServerFrames = false;
            break;
        }
        $rainServerEpoch = $rainServerDate->getTimestamp();
        if ($previousRainServerEpoch !== null && $previousRainServerEpoch - $rainServerEpoch !== 3600) {
            $validRainServerFrames = false;
            break;
        }
        $rainServerTimelineTimes[] = $rainServerTime;
        $previousRainServerEpoch = $rainServerEpoch;
    }
    $rainServerTimelineValid = $validRainServerFrames &&
        count($rainServerTimelineTimes) === count($rainServerFrames);
}
if ($rainServerTimelineValid) {
    $exactRainTimes = [];
    foreach ($rainServerTimelineTimes as $rainServerTime) {
        if (H60BNativeGridArchive::pathForObservation($rainServerTime, $prefetchCacheRoot) !== null) {
            $exactRainTimes[] = $rainServerTime;
        }
    }
    $selectedRainTimeline = ObservedFrameTimeline::select($rainServerTimelineTimes, $exactRainTimes);
    $rainServerTimelineTimes = array_values(array_map(
        static fn(array $frame): string => (string)$frame['time'],
        $selectedRainTimeline
    ));
    $rainServerTimelineValid = $rainServerTimelineTimes !== [];
}
if (!$rainServerTimelineValid && is_file($rainServerTimelinePath)) {
    error_log('GaugeIQ rain-server timeline ignored: manifest is invalid; retaining the existing acquisition path.');
}

// Resolve the cloud-only frame schedule for lightning. Lightning remains on its
// existing independent schedule and is not moved by the rain-server timeline.
$workerSchedule = (static function (): array {
    $previousGet = $_GET ?? [];
    $_GET = ['location_id' => 1];
    ob_start();
    try {
        require __DIR__ . '/../public/api/weather-map-frames.php';
        $response = (string)ob_get_contents();
    } finally {
        ob_end_clean();
        $_GET = $previousGet;
    }
    $schedule = json_decode($response, true);
    $frames = is_array($schedule['frames'] ?? null) ? $schedule['frames'] : [];
    $times = [];
    foreach ($frames as $frame) {
        $time = is_array($frame) ? (string)($frame['time'] ?? '') : '';
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z$/D', $time) === 1) $times[] = $time;
    }
    $times = array_values(array_unique($times));
    if (count($times) !== 4) return ['times' => [], 'cadence' => ''];
    $epochs = array_map(static fn(string $time): int => (new DateTimeImmutable($time))->getTimestamp(), $times);
    $intervalSeconds = abs($epochs[0] - $epochs[1]);
    if (!in_array($intervalSeconds, [1800, 3600], true)) return ['times' => [], 'cadence' => ''];
    for ($i = 1; $i < 4; $i++) {
        if (abs($epochs[$i - 1] - $epochs[$i]) !== $intervalSeconds) {
            return ['times' => [], 'cadence' => ''];
        }
    }
    return [
        'times' => $times,
        'cadence' => $intervalSeconds === 1800 ? 'approximately-30-minute' : 'approximately-hourly',
    ];
})();
$workerScheduleTimes = $workerSchedule['times'];
$workerScheduleCadence = $workerSchedule['cadence'];
require_once __DIR__ . '/../app/ObservedFeedWorkerRunner.php';
$h60bCandidateTimes = [];
if (count($workerScheduleTimes) === 4) {
    if (!$rainServerTimelineValid) {
        foreach ($workerScheduleTimes as $cloudTime) {
            $cloudEpoch = (new DateTimeImmutable($cloudTime, new DateTimeZone('UTC')))->getTimestamp();
            for ($offset = -3600; $offset <= 3600; $offset += 900) {
                $h60bCandidateTimes[$cloudEpoch + $offset] = gmdate('Y-m-d\\TH:i:s\\Z', $cloudEpoch + $offset);
            }
        }
        ksort($h60bCandidateTimes, SORT_NUMERIC);
        putenv('GAUGEIQ_H60B_CANDIDATE_TIMES=' . implode(',', array_values($h60bCandidateTimes)));
        ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-h60b-native-local.sh', 'H-SAF H60B');
        putenv('GAUGEIQ_H60B_CANDIDATE_TIMES');
    }
    // Lightning keeps its existing independent cloud-only frame schedule.
    putenv('GAUGEIQ_OBSERVATION_FRAME_TIMES=' . implode(',', $workerScheduleTimes));
    ObservedFeedWorkerRunner::run(dirname(__DIR__), __DIR__ . '/refresh-lightning-native-local.sh', 'MTG-LI lightning');
    putenv('GAUGEIQ_OBSERVATION_FRAME_TIMES');
} elseif (!$rainServerTimelineValid) {
    error_log('GaugeIQ observed-feed workers skipped: four consistent cloud frame timestamps at the selected cadence were not available.');
}

$statusPath = dirname(__DIR__) . '/storage/eumetsat-prefetch-status.json';
$statusDir = dirname($statusPath);
if (!is_dir($statusDir)) @mkdir($statusDir, 0750, true);
$prefetchStartedAt = gmdate('c');
$prefetchDiagnostics = [];
$locationProgress = [];
$downloadedTileRequests = 0;
$downloadedBytes = 0;
$publishTileProgress = static function () use ($statusPath, $prefetchStartedAt, &$prefetchDiagnostics, &$locationProgress, &$downloadedTileRequests, &$downloadedBytes): void {
    $total = max(1, (int)($locationProgress['total_tiles'] ?? 1));
    $completed = min($total, (int)($locationProgress['completed_tiles'] ?? 0));
    $locationProgress['percent'] = (int)floor(($completed / $total) * 100);
    $state = [
        'status' => 'running', 'started_at' => $prefetchStartedAt,
        'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
        'diagnostics' => $prefetchDiagnostics,
        'progress' => array_merge($locationProgress, ['downloaded_tiles' => $downloadedTileRequests, 'downloaded_bytes' => $downloadedBytes]),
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
// Build a cloud-only overlay from the EUMETSAT classification mask and
// Natural Colour Enhanced RGB. Clear land and sea are both fully transparent;
// cloud pixels retain their real satellite RGB and share one opacity control.
$recolourCloudMask = static function (string $png, ?string $satellitePng, string $time, int $z, int $tileX, int $tileY): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng') || !function_exists('imagecopyresampled') || !is_string($satellitePng)) return null;
    $source = @imagecreatefromstring($png);
    $satellite = @imagecreatefromstring($satellitePng);
    if ($source === false || $satellite === false) {
        if ($source !== false) imagedestroy($source);
        if ($satellite !== false) imagedestroy($satellite);
        return null;
    }
    $width = imagesx($source);
    $height = imagesy($source);
    // Request Natural Colour Enhanced RGB at the same native 1024px
    // resolution as the cloud classification mask; do not upscale a 512px source.
    if ($satellite !== false && (imagesx($satellite) !== $width || imagesy($satellite) !== $height)) {
        $resampled = imagecreatetruecolor($width, $height);
        if ($resampled === false) {
            imagedestroy($source);
            imagedestroy($satellite);
            return null;
        }
        imagealphablending($resampled, false);
        imagesavealpha($resampled, true);
        if (!imagecopyresampled($resampled, $satellite, 0, 0, 0, 0, $width, $height, imagesx($satellite), imagesy($satellite))) {
            imagedestroy($source);
            imagedestroy($satellite);
            imagedestroy($resampled);
            return null;
        }
        imagedestroy($satellite);
        $satellite = $resampled;
    }
    $target = imagecreatetruecolor($width, $height);
    imagealphablending($target, false);
    imagesavealpha($target, true);
    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
    imagefill($target, 0, 0, $transparent);
    // Calculate the solar position for each cloud pixel. The gradual twilight
    // transition avoids a hard day/night seam across the satellite image.
    try {
        // EUMETSAT observation timestamps are UTC. Parse and normalise explicitly
        // so PHP's server default timezone (often Africa/Johannesburg, UTC+2)
        // can never shift the solar terminator or twilight treatment.
        $utc = (new DateTimeImmutable($time, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        imagedestroy($source); imagedestroy($satellite); imagedestroy($target);
        return null;
    }
    $dayOfYear = (int)$utc->format('z') + 1;
    $utcHour = (int)$utc->format('G')
        + ((int)$utc->format('i') / 60.0)
        + ((int)$utc->format('s') / 3600.0);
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

$fetchEumetsatPng = static function (string $url, int $timeout = 45) use (&$downloadedTileRequests, &$downloadedBytes): array {
    $last = ['png' => null, 'status' => 0, 'type' => '', 'error' => '', 'attempts' => 0];
    $retryableStatuses = [0, 408, 425, 429, 500, 502, 503, 504];
    // EUMETSAT's WMS occasionally returns a short-lived 503 while serving
    // otherwise healthy observations. Give that transient upstream failure a
    // longer recovery window instead of abandoning the entire four-frame set.
    $retryDelays = [1, 2, 4, 8, 12];
    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $ch = curl_init($url);
        if ($ch === false) {
            $last['error'] = 'Could not initialize EUMETSAT tile request.';
            $last['attempts'] = $attempt;
            break;
        }
        $retryAfter = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Accept: image/png'],
            CURLOPT_USERAGENT => 'GaugeIQ-WeatherMap/1.0',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$retryAfter): int {
                if (stripos($header, 'Retry-After:') === 0) {
                    $retryAfter = trim(substr($header, strlen('Retry-After:')));
                }
                return strlen($header);
            },
        ]);
        $png = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);
        $valid = is_string($png) && $status === 200 &&
            stripos($type, 'image/png') !== false &&
            substr($png, 0, 8) === "\x89PNG\r\n\x1a\n";
        $sample = '';
        if (!$valid && is_string($png)) {
            $sample = trim(html_entity_decode(strip_tags(substr($png, 0, 1200)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $sample = preg_replace('/\\s+/', ' ', $sample) ?? '';
            if (strlen($sample) > 220) $sample = substr($sample, 0, 220) . '…';
        }
        $last = [
            'png' => $valid ? $png : null,
            'status' => $status,
            'type' => $type,
            'error' => $error,
            'attempts' => $attempt,
            'sample' => $sample,
        ];
        if ($valid) {
            $downloadedTileRequests++;
            $downloadedBytes += strlen($png);
            return $last;
        }
        $retryableResponse = in_array($status, $retryableStatuses, true) || ($status === 200 && !$valid);
        if (!$retryableResponse || $attempt >= 6) {
            break;
        }
        $retryDelay = null;
        if ($retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                $retryDelay = (int)$retryAfter;
            } else {
                $retryAt = strtotime($retryAfter);
                if ($retryAt !== false) $retryDelay = max(0, $retryAt - time());
            }
        }
        $retryDelay = max(1, min(20, $retryDelay ?? ($retryDelays[$attempt - 1] ?? 12)));
        sleep($retryDelay);
    }
    return $last;
};

// Fetch Natural Colour Enhanced RGB on the exact same Web Mercator tile bounds
// as the cloud mask. A missing RGB tile is a preparation failure, never a fake mask.
$fetchCloudSatellitePng = static function (string $time, int $z, int $x, int $y) use ($fetchEumetsatPng): ?string {
    $world = 20037508.342789244;
    $count = 1 << $z;
    $span = (2.0 * $world) / $count;
    $minX = -$world + $x * $span;
    $maxX = $minX + $span;
    $maxY = $world - $y * $span;
    $minY = $maxY - $span;
    $requestSize = 1024;
    $params = [
        'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
        'layers' => 'msg_fes:rgb_naturalenhncd', 'styles' => '', 'format' => 'image/png',
        'transparent' => 'true', 'width' => (string)$requestSize, 'height' => (string)$requestSize,
        'crs' => 'EPSG:3857',
        'bbox' => implode(',', array_map(static fn(float $v): string => sprintf('%.3f', $v), [$minX, $minY, $maxX, $maxY])),
        'time' => $time,
    ];
    $url = 'https://view.eumetsat.int/geoserver/ows?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $result = $fetchEumetsatPng($url);
    return is_string($result['png'] ?? null) ? $result['png'] : null;
};

$activeFrameTimesByRegion = [];
$activePreparedMarkers = [];

foreach ($locations as $locationId) {
    // Satellite frame preparation is independent of optional rain-intelligence
    // services. Rain confirmation has its own execution path and must never be
    // loaded from this EUMETSAT tile-publication cron.

    // Reuse the exact authoritative server-side timestamp selection used by
    // the public API. Buffer its JSON response instead of making an HTTP loopback.
    $oldGet = $_GET;
    $_GET = ['location_id' => $locationId];
    if ($rainServerTimelineValid) {
        $_GET['selected_times'] = implode(',', $rainServerTimelineTimes);
    }
    ob_start();
    try {
        require __DIR__ . '/../public/api/weather-map-frames.php';
        $json = (string)ob_get_contents();
    } finally {
        ob_end_clean();
        $_GET = $oldGet;
    }
    $schedule = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    // The catalogue can advance while a long prefetch is running. Keep every
    // location and optional feed on the one timestamp set captured before the
    // workers started, rather than silently switching frames mid-run.
    if (!$rainServerTimelineValid && count($workerScheduleTimes) === 4 &&
        is_array($schedule['frames'] ?? null) && count($schedule['frames']) === 4) {
        foreach ($workerScheduleTimes as $slot => $scheduledTime) {
            if (!is_array($schedule['frames'][$slot] ?? null)) {
                throw new RuntimeException('The location-specific EUMETSAT frame set is invalid.');
            }
            $schedule['frames'][$slot]['slot'] = $slot;
            $schedule['frames'][$slot]['time'] = $scheduledTime;
        }
        $schedule['cadence'] = $workerScheduleCadence;
    }
    $scheduleCadence = (string)($schedule['cadence'] ?? '');
    $expectedFrameCount = in_array($scheduleCadence, ['approximately-hourly', 'approximately-30-minute', 'approximately-hourly-fallback'], true)
        ? count(is_array($schedule['frames'] ?? null) ? $schedule['frames'] : [])
        : 0;
    if (!is_array($schedule['frames'] ?? null) || $expectedFrameCount < 1 ||
        $expectedFrameCount > 4 || count($schedule['frames']) !== $expectedFrameCount) {
        $reason = is_array($schedule) ? trim((string)($schedule['error'] ?? '')) : '';
        throw new RuntimeException('The EUMETSAT API did not return the expected complete observed frame set for Location ' . $locationId . '.' . ($reason !== '' ? ' ' . $reason : ''));
    }
    // H60B observations are genuine quarter-hour products (:00, :15, :30,
    // :45). Prefer a four-frame hourly rainfall sequence; if unavailable,
    // accept four observations 30 minutes apart. Each rainfall observation
    // must map to its corresponding cloud frame within +/-60 minutes.
    $nativeGridPathsByTime = [];
    $nativeGridFingerprintsByTime = [];
    $nativeGridObservationTimesByFrame = [];
    $nativeCandidatesByEpoch = [];
    foreach (array_keys($h60bCandidateTimes) as $candidateEpoch) {
        $candidateTime = (string)$h60bCandidateTimes[$candidateEpoch];
        $candidatePath = H60BNativeGridArchive::pathForObservation($candidateTime, $prefetchCacheRoot);
        if (is_string($candidatePath)) {
            $candidateFingerprint = hash_file('sha256', $candidatePath);
            if (is_string($candidateFingerprint) && preg_match('/^[a-f0-9]{64}$/', $candidateFingerprint) === 1) {
                $minute = (int)gmdate('i', (int)$candidateEpoch);
                if (!in_array($minute, [0, 15, 30, 45], true)) continue;
                $nativeCandidatesByEpoch[(int)$candidateEpoch] = [
                    'time' => $candidateTime,
                    'epoch' => (int)$candidateEpoch,
                    'path' => $candidatePath,
                    'sha256' => $candidateFingerprint,
                ];
            }
        }
    }
    krsort($nativeCandidatesByEpoch, SORT_NUMERIC);
    $cloudFrameTimes = array_values(array_map(
        static fn(array $frame): string => (string)($frame['time'] ?? ''),
        $schedule['frames']
    ));
    $cloudFrameEpochs = array_map(
        static fn(string $time): int => (new DateTimeImmutable($time, new DateTimeZone('UTC')))->getTimestamp(),
        $cloudFrameTimes
    );

    // Find a distinct, consistently spaced rainfall sequence before assigning
    // any H60B product to a published cloud frame. The 30-minute sequence can
    // therefore use quarter-hour source timestamps such as :00, :15, :30, :45.
    $selectedRainCandidates = null;
    foreach ([3600, 1800] as $rainCadenceSeconds) {
        foreach (array_keys($nativeCandidatesByEpoch) as $anchorEpoch) {
            $sequence = [];
            $complete = true;
            for ($slot = 0; $slot < 4; $slot++) {
                $requiredEpoch = (int)$anchorEpoch - ($slot * $rainCadenceSeconds);
                $candidate = $nativeCandidatesByEpoch[$requiredEpoch] ?? null;
                if (!is_array($candidate) ||
                    !isset($cloudFrameEpochs[$slot]) ||
                    abs($candidate['epoch'] - $cloudFrameEpochs[$slot]) > 3600) {
                    $complete = false;
                    break;
                }
                $sequence[] = $candidate;
            }
            if ($complete) {
                $selectedRainCandidates = $sequence;
                break 2;
            }
        }
    }

    foreach ($cloudFrameTimes as $slot => $cloudTime) {
        $cloudEpoch = $cloudFrameEpochs[$slot];
        $best = is_array($selectedRainCandidates[$slot] ?? null)
            ? $selectedRainCandidates[$slot]
            : null;
        if ($best === null) {
            // Preserve the existing optional per-frame overlay when a complete
            // rainfall sequence is unavailable; never substitute a fake frame.
            foreach ($nativeCandidatesByEpoch as $candidate) {
                $age = abs($candidate['epoch'] - $cloudEpoch);
                if ($age > 3600) continue;
                if ($best === null || $age < $best['age'] ||
                    ($age === $best['age'] && $candidate['epoch'] < $best['epoch'])) {
                    $best = $candidate + ['age' => $age];
                }
            }
        }
        $nativeGridPathsByTime[$cloudTime] = $best['path'] ?? null;
        $nativeGridFingerprintsByTime[$cloudTime] = $best['sha256'] ?? '';
        $nativeGridObservationTimesByFrame[$cloudTime] = $best !== null ? $best['time'] : null;
    }
    $diagnostics = is_array($schedule['diagnostics'] ?? null) ? $schedule['diagnostics'] : [];
    $latestByLayer = is_array($diagnostics['latestByLayer'] ?? null) ? $diagnostics['latestByLayer'] : [];
    $prefetchDiagnostics[$locationId] = [
        'cadence' => $scheduleCadence,
        'expectedFrameCount' => $expectedFrameCount,
        'latestByLayer' => $latestByLayer,
        'latestCommon' => $diagnostics['latestCommon'] ?? null,
        'latestCommonAgeMinutes' => $diagnostics['latestCommonAgeMinutes'] ?? null,
        'selectedFrames' => array_values(array_map(static fn(array $f): string => (string)($f['time'] ?? ''), $schedule['frames'])),
        'h60bCandidateTimes' => array_values($h60bCandidateTimes),
        'rainMatches' => $nativeGridObservationTimesByFrame,
    ];
    // Measure when each catalogue observation is first detected by GaugeIQ.
    // This is an upper-bound publication-delay sample (the true publication
    // time may be earlier); repeated cron checks do not create duplicate samples.
    $catalogueCheckedAt = gmdate('c');
    $latencyHistoryPath = dirname(__DIR__) . '/storage/eumetsat-observation-latency.json';
    $latencyHistory = [];
    $latencyHandle = fopen($latencyHistoryPath, 'c+');
    if ($latencyHandle !== false && flock($latencyHandle, LOCK_EX)) {
        rewind($latencyHandle);
        $existingLatencyJson = stream_get_contents($latencyHandle);
        $decodedLatency = is_string($existingLatencyJson) ? json_decode($existingLatencyJson, true) : null;
        if (is_array($decodedLatency)) $latencyHistory = $decodedLatency;
        $seen = is_array($latencyHistory['seen'] ?? null) ? $latencyHistory['seen'] : [];
        $samples = is_array($latencyHistory['samples'] ?? null) ? $latencyHistory['samples'] : [];
        $layerAgeMinutes = [];
        foreach ($latestByLayer as $layerName => $observationTime) {
            try {
                $observationTimestamp = (new DateTimeImmutable((string)$observationTime, new DateTimeZone('UTC')))->getTimestamp();
                $ageMinutes = max(0, (int)floor((time() - $observationTimestamp) / 60));
                $layerAgeMinutes[$layerName] = $ageMinutes;
                $sampleKey = $locationId . '|' . $layerName . '|' . (string)$observationTime;
                if (!isset($seen[$sampleKey])) {
                    $seen[$sampleKey] = $catalogueCheckedAt;
                    $samples[] = [
                        'location_id' => (int)$locationId,
                        'layer' => (string)$layerName,
                        'observation_at' => (string)$observationTime,
                        'first_detected_at' => $catalogueCheckedAt,
                        'detection_delay_minutes' => $ageMinutes,
                        'measurement' => 'upper_bound_from_observation_timestamp_to_first_catalogue_detection',
                    ];
                }
            } catch (Throwable) {
                $layerAgeMinutes[$layerName] = null;
            }
        }
        // Bound storage while retaining enough samples to compare publication behaviour.
        if (count($samples) > 200) $samples = array_slice($samples, -200);
        if (count($seen) > 400) $seen = array_slice($seen, -400, null, true);
        $latencyHistory = [
            'updated_at' => $catalogueCheckedAt,
            'sample_count' => count($samples),
            'latest_layer_age_minutes' => $layerAgeMinutes,
            'seen' => $seen,
            'samples' => $samples,
        ];
        $encodedLatency = json_encode($latencyHistory, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        rewind($latencyHandle);
        ftruncate($latencyHandle, 0);
        fwrite($latencyHandle, $encodedLatency);
        fflush($latencyHandle);
        flock($latencyHandle, LOCK_UN);
        fclose($latencyHandle);
    }
    $prefetchDiagnostics[$locationId] = [
        'cadence' => $scheduleCadence,
        'expectedFrameCount' => $expectedFrameCount,
        'catalogueCheckedAt' => $catalogueCheckedAt,
        'latestByLayer' => $latestByLayer,
        'latestLayerAgeMinutes' => $layerAgeMinutes ?? [],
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
        "EUMETSAT catalogue Location %s: cloud latest %s; precipitation latest %s; latest common %s (%s min old).\n",
        $locationId,
        (string)($latestByLayer['msg_fes:clm'] ?? 'unknown'),
        (string)($latestByLayer['msg_fes:h60b'] ?? 'unknown'),
        (string)($diagnostics['latestCommon'] ?? 'unknown'),
        (string)($diagnostics['latestCommonAgeMinutes'] ?? 'unknown')
    );
    foreach ($schedule['frames'] as $scheduledFrame) {
        printf("EUMETSAT selected frame Location %s: %s\n", $locationId, (string)($scheduledFrame['time'] ?? 'unknown'));
    }
    $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId, $config);
    [$west, $south, $east, $north] = $bounds;
    $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));

    // Record the exact rectangular bounds and the XYZ tile footprint used by
    // this run. Counts mirror the same Web Mercator range calculations below.
    $tileCoverage = [];
    $tilesPerFramePerLayer = 0;
    for ($z = 2; $z <= 2; $z++) {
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
        'sourceObservations' => count($schedule['frames']),
        'interpolatedFrames' => 0,
        'maximumTilesForSelectedObservedFrames' => $tilesPerFramePerLayer * 2 * count($schedule['frames']),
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

    // The strip counts tile positions, not individual PNG requests. A cloud tile's
    // separate Natural Colour RGB request is part of that tile, not another tile.
    $downloadedTileRequests = 0;
    $downloadedBytes = 0;
    $totalDownloadRequests = 0;
    foreach ($schedule['frames'] as $progressFrame) {
        $progressTime = (string)($progressFrame['time'] ?? '');
        $totalDownloadRequests += $tilesPerFramePerLayer *
            (is_string($nativeGridPathsByTime[$progressTime] ?? null) ? 2 : 1);
    }
    $locationProgress = [
        'location' => (string)$locationId, 'frame' => '', 'layer' => '', 'zoom' => null,
        'tile' => '', 'stage' => 'starting', 'downloaded_tiles' => 0,
        'total_downloads' => $totalDownloadRequests,
        'downloaded_tile_positions' => 0,
        'completed_tiles' => 0, 'total_tiles' => $totalDownloadRequests,
    ];
    $publishTileProgress();

    $verifiedEndpointFrames = [];
    $frameWork = [];
    $recolourWork = [];

    // PASS 1: download missing cloud-mask and Natural Colour RGB tiles sequentially.
    // Rainfall comes from the timestamp-matched native NetCDF archive in PASS 2.
    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $time) {
            throw new RuntimeException('Invalid observed frame timestamp.');
        }
        $frameWork[$time] = [
            'date' => $date,
            'content_changed' => false,
            'cloud_satellite_complete' => true,
        ];

        foreach (['precipitation' => null, 'cloud_cover' => 'msg_fes:clm'] as $variable => $layer) {
            if ($variable === 'precipitation' && !is_string($nativeGridPathsByTime[$time] ?? null)) {
                continue;
            }
            foreach ($tileCoverage as $coverage) {
                $z = (int)$coverage['zoom'];
                $count = 1 << $z;
                for ($x = (int)$coverage['xMin']; $x <= (int)$coverage['xMax']; $x++) {
                    for ($y = (int)$coverage['yMin']; $y <= (int)$coverage['yMax']; $y++) {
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
                        $cloudColourMarker = $path . '.cloud-colour-v14';
                        $precipitationColourMarker = $path . '.precip-netcdf-v1';
                        $nativeFingerprint = isset($precipitationFailedByTime[$time]) ? '' : (string)($nativeGridFingerprintsByTime[$time] ?? '');
                        $expectedTilePixels = $variable === 'cloud_cover' ? 1024 : 512;
                        clearstatcache(true, $path);
                        $cachedImageSize = is_file($path) ? @getimagesize($path) : false;
                        $cachedTileReady = is_file($path) && filesize($path) > 8 &&
                            file_get_contents($path, false, null, 0, 8) === "\x89PNG\r\n\x1a\n" &&
                            is_array($cachedImageSize) &&
                            (int)$cachedImageSize[0] === $expectedTilePixels &&
                            (int)$cachedImageSize[1] === $expectedTilePixels &&
                            ($variable !== 'cloud_cover' || is_file($cloudColourMarker)) &&
                            ($variable !== 'precipitation' || (
                                is_file($precipitationColourMarker) &&
                                trim((string)@file_get_contents($precipitationColourMarker)) ===
                                    ($nativeFingerprint !== '' ? 'netcdf-v1:' . $nativeFingerprint : 'netcdf-unavailable-v1')
                            ));

                        if (!$cachedTileReady) {
                            // Keep raw sources separate from the published/recoloured PNG.
                            // A processed tile is never fed back into a recolour operation.
                            $rawPath = $path . '.raw-source.png';
                            $satelliteRawPath = $path . '.raw-satellite.png';
                            $rawValid = static function (string $file, int $pixels): bool {
                                if (!is_file($file) || (int)(filesize($file) ?: 0) <= 8 ||
                                    file_get_contents($file, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n") return false;
                                $size = @getimagesize($file);
                                return is_array($size) && (int)$size[0] === $pixels && (int)$size[1] === $pixels;
                            };

                            if ($variable === 'cloud_cover' && !$rawValid($rawPath, $expectedTilePixels)) {
                                $world = 20037508.342789244;
                                $span = (2.0 * $world) / $count;
                                $minX = -$world + $x * $span;
                                $maxX = $minX + $span;
                                $maxY = $world - $y * $span;
                                $minY = $maxY - $span;
                                $params = [
                                    'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
                                    'layers' => $layer, 'styles' => '', 'format' => 'image/png',
                                    'transparent' => 'true', 'width' => (string)$expectedTilePixels, 'height' => (string)$expectedTilePixels,
                                    'crs' => 'EPSG:3857',
                                    'bbox' => implode(',', array_map(static fn(float $v): string => sprintf('%.3f', $v), [$minX, $minY, $maxX, $maxY])),
                                    'time' => $time,
                                ];
                                $url = 'https://view.eumetsat.int/geoserver/ows?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
                                $fetchResult = $fetchEumetsatPng($url);
                                $rawPng = $fetchResult['png'] ?? null;
                                $status = (int)($fetchResult['status'] ?? 0);
                                $type = (string)($fetchResult['type'] ?? '');
                                $error = (string)($fetchResult['error'] ?? '');
                                if (!is_string($rawPng)) {
                                    $signature = 'no-valid-png-after-' . (int)($fetchResult['attempts'] ?? 0) . '-attempts';
                                    throw new RuntimeException(
                                        'EUMETSAT prefetch rejected ' . $variable . ' tile ' . $z . '/' . $x . '/' . $y .
                                        ' (HTTP ' . $status . ', content-type ' . ($type !== '' ? $type : 'unknown') .
                                        ', ' . $signature . ')' .
                                        ($error !== '' ? '; cURL: ' . $error : '') .
                                        (!empty($fetchResult['sample']) ? '; response: ' . $fetchResult['sample'] : '')
                                    );
                                }
                                $rawTmp = $rawPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($rawTmp, $rawPng, LOCK_EX) !== strlen($rawPng) || !rename($rawTmp, $rawPath)) {
                                    @unlink($rawTmp);
                                    throw new RuntimeException('Could not save raw EUMETSAT source tile.');
                                }
                            }

                            if ($variable === 'cloud_cover' && !$rawValid($satelliteRawPath, $expectedTilePixels)) {
                                $satellitePng = $fetchCloudSatellitePng($time, $z, $x, $y);
                                if ($satellitePng === null) {
                                    $frameWork[$time]['cloud_satellite_complete'] = false;
                                    throw new RuntimeException('Natural Colour Enhanced RGB unavailable for cloud tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
                                }
                                $satelliteTmp = $satelliteRawPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($satelliteTmp, $satellitePng, LOCK_EX) !== strlen($satellitePng) || !rename($satelliteTmp, $satelliteRawPath)) {
                                    @unlink($satelliteTmp);
                                    throw new RuntimeException('Could not save raw Natural Colour Enhanced RGB tile.');
                                }
                            }

                            $recolourWork[] = [
                                'time' => $time, 'variable' => $variable, 'path' => $path,
                                'raw_path' => $rawPath, 'satellite_raw_path' => $satelliteRawPath,
                                'native_grid_path' => $nativeGridPathsByTime[$time],
                                'native_grid_fingerprint' => $nativeGridFingerprintsByTime[$time],
                                'time_string' => $time, 'z' => $z, 'x' => $x, 'y' => $y,
                            ];
                            $frameWork[$time]['content_changed'] = true;
                        }

                        $locationProgress['downloaded_tile_positions'] = (int)($locationProgress['downloaded_tile_positions'] ?? 0) + 1;
                        $locationProgress['completed_tiles'] = (int)($locationProgress['completed_tiles'] ?? 0) + 1;
                        $publishTileProgress();
                    }
                }
            }
        }
    }

    // PASS 2: only after every required EUMETSAT download has succeeded, recolour
    // the staged originals locally. Requests remain strictly sequential (one at a time).
    $locationProgress['stage'] = 'downloads complete';
    $locationProgress['completed_tiles'] = (int)$locationProgress['total_tiles'];
    $publishTileProgress();
    $locationProgress['stage'] = 'recolouring';
    $locationProgress['completed_tiles'] = 0;
    $locationProgress['total_tiles'] = count($recolourWork);
    $locationProgress['recolour_total_tiles'] = count($recolourWork);
    $locationProgress['recoloured_tiles'] = 0;
    $publishTileProgress();

    $nativeRenderedTilesByTime = [];
    $precipitationFailedByTime = [];
    foreach ($recolourWork as $work) {
        $time = $work['time'];
        $variable = $work['variable'];
        $path = $work['path'];
        $z = (int)$work['z']; $x = (int)$work['x']; $y = (int)$work['y'];
        if ($variable === 'precipitation') {
            if (isset($precipitationFailedByTime[$time])) continue;
            $nativeTileKey = $z . '/' . $x . '/' . $y;
            if (is_string($work['native_grid_path'] ?? null)) {
                if (!isset($nativeRenderedTilesByTime[$time])) {
                    $requestedNativeTiles = [];
                    foreach ($tileCoverage as $coverage) {
                        for ($tileX = (int)$coverage['xMin']; $tileX <= (int)$coverage['xMax']; $tileX++) {
                            for ($tileY = (int)$coverage['yMin']; $tileY <= (int)$coverage['yMax']; $tileY++) {
                                $requestedNativeTiles[] = [
                                    'z' => (int)$coverage['zoom'],
                                    'x' => $tileX,
                                    'y' => $tileY,
                                ];
                            }
                        }
                    }
                    try {
                        $nativeRenderedTilesByTime[$time] = H60BNativeGrid::renderTiles(
                            (string)$work['native_grid_path'],
                            $requestedNativeTiles,
                            2,
                            512
                    );
                    } catch (Throwable $error) {
                        $precipitationFailedByTime[$time] = true;
                        printf("H60B precipitation unavailable for %s; cloud publication continues: %s\n", $time, $error->getMessage());
                        continue;
                    }
                }
                $recoloured = $nativeRenderedTilesByTime[$time][$nativeTileKey] ?? null;
            } else {
                // A missing exact-time H60B grid means rainfall is unavailable
                // for this frame. Keep the cloud observation and never reuse
                // an older precipitation tile as a substitute.
                continue;
            }
            if (!is_string($recoloured) || substr($recoloured, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                $precipitationFailedByTime[$time] = true;
                unset($nativeRenderedTilesByTime[$time]);
                printf("H60B precipitation renderer returned an invalid tile for %s; cloud publication continues.\n", $time);
                continue;
            }
        } else {
            $rawPng = is_file($work['raw_path']) ? file_get_contents($work['raw_path']) : false;
            if (!is_string($rawPng) || substr($rawPng, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                throw new RuntimeException('Staged raw cloud source PNG is missing or invalid for ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
            }
            $satellitePng = is_file($work['satellite_raw_path']) ? file_get_contents($work['satellite_raw_path']) : false;
            if (!is_string($satellitePng) || substr($satellitePng, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                throw new RuntimeException('Staged Natural Colour RGB PNG is missing or invalid for cloud tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
            }
            $recoloured = $recolourCloudMask($rawPng, $satellitePng, $time, $z, $x, $y);
            if ($recoloured === null) {
                throw new RuntimeException('Cloud tile recolouring failed for ' . $time . ' tile ' . $z . '/' . $x . '/' . $y . '; refusing to publish an unprocessed cloud mask.');
            }
        }

        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($tmp, $recoloured, LOCK_EX) !== strlen($recoloured) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Could not atomically store recoloured EUMETSAT observation tile.');
        }
        // The earlier cache-read pass may have cached a negative stat result for
        // this path. Clear PHP's per-request stat cache after the atomic rename so
        // the verification pass sees the newly published PNG, not that stale miss.
        clearstatcache(true, $path);
        if ($variable === 'precipitation') {
            file_put_contents($path . '.precip-netcdf-v1', 'netcdf-v1:' . (string)$work['native_grid_fingerprint'], LOCK_EX);
            @unlink($path . '.precip-colour-v2');
        } else {
            file_put_contents($path . '.cloud-colour-v14', 'v14', LOCK_EX);
        }
        // Native NetCDF is the rainfall source for both map and radar; raw WMS
        // precipitation images are never retained or consumed as rainfall data.
        @unlink($work['raw_path']);
        @unlink($work['satellite_raw_path']);
        $locationProgress['frame'] = $time;
        $locationProgress['layer'] = $variable;
        $locationProgress['tile'] = $z . '/' . $x . '/' . $y;
        $locationProgress['completed_tiles'] = (int)$locationProgress['completed_tiles'] + 1;
        $locationProgress['recoloured_tiles'] = (int)$locationProgress['completed_tiles'];
        $publishTileProgress();
    }

    // Verify every frame only after the complete recolouring pass has finished.
    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $date = $frameWork[$time]['date'];
        $frameContentChanged = (bool)$frameWork[$time]['content_changed'];
        $cloudSatelliteComplete = (bool)$frameWork[$time]['cloud_satellite_complete'];
        foreach (['precipitation', 'cloud_cover'] as $verifyVariable) {
            if ($verifyVariable === 'precipitation' && !is_string($nativeGridPathsByTime[$time] ?? null)) {
                continue;
            }
            foreach ($tileCoverage as $coverage) {
                $verifyZoom = (int)$coverage['zoom'];
                for ($verifyX = (int)$coverage['xMin']; $verifyX <= (int)$coverage['xMax']; $verifyX++) {
                    for ($verifyY = (int)$coverage['yMin']; $verifyY <= (int)$coverage['yMax']; $verifyY++) {
                        $verifyPath = $prefetchCacheRoot . '/' . $regionHash . '/' . $date->format('YmdHi') .
                            '/' . $verifyVariable . '/' . $verifyZoom . '/' . $verifyX . '/' . $verifyY . '.png';
                        $expectedVerifyPixels = $verifyVariable === 'cloud_cover' ? 1024 : 512;
                        clearstatcache(true, $verifyPath);
                        $signature = is_file($verifyPath) && (int)(filesize($verifyPath) ?: 0) > 8
                            ? file_get_contents($verifyPath, false, null, 0, 8)
                            : false;
                        $size = is_file($verifyPath) ? @getimagesize($verifyPath) : false;
                        if ($signature !== "\x89PNG\r\n\x1a\n" || !is_array($size) ||
                            (int)$size[0] !== $expectedVerifyPixels ||
                            (int)$size[1] !== $expectedVerifyPixels) {
                            $actualBytes = is_file($verifyPath) ? (int)(filesize($verifyPath) ?: 0) : 0;
                            $actualDimensions = is_array($size)
                                ? ((int)$size[0] . 'x' . (int)$size[1])
                                : 'unreadable';
                            throw new RuntimeException('Cannot publish observed frame ' . $time .
                                ': missing or invalid ' . $verifyVariable . ' tile ' .
                                $verifyZoom . '/' . $verifyX . '/' . $verifyY .
                                ' (exists=' . (is_file($verifyPath) ? 'yes' : 'no') .
                                ', bytes=' . $actualBytes . ', dimensions=' . $actualDimensions . ').');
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
        $cloudStyleVersion = $cloudSatelliteComplete ? 14 : 0;
        $previousMarker = $previousFrameMarkers[$time] ?? null;
        $nativeFingerprint = (string)($nativeGridFingerprintsByTime[$time] ?? '');
        $previousMarkerMatches = is_array($previousMarker) &&
            ($previousMarker['time'] ?? '') === $time &&
            ($previousMarker['bounds'] ?? null) === $bounds &&
            (int)($previousMarker['minZoom'] ?? 0) === 2 &&
            (int)($previousMarker['maxZoom'] ?? 0) === 2 &&
            (int)($previousMarker['cloudStyleVersion'] ?? 0) === $cloudStyleVersion &&
            ($previousMarker['rainfallSource'] ?? '') === 'H60B native NetCDF' &&
            (float)($previousMarker['rainfallThresholdMmPerHour'] ?? 0.0) === 0.2 &&
            (bool)($previousMarker['precipitationAvailable'] ?? false) === ($nativeFingerprint !== '') &&
            ($previousMarker['nativeGridSha256'] ?? '') === $nativeFingerprint &&
            !empty($previousMarker['preparedAt']);
        $preparedAt = !$frameContentChanged && $previousMarkerMatches
            ? (string)$previousMarker['preparedAt']
            : gmdate('c');
        $markerData = [
            'time' => $time, 'bounds' => $bounds, 'preparedAt' => $preparedAt,
            'minZoom' => 2, 'maxZoom' => 2, 'cloudStyleVersion' => $cloudStyleVersion,
            'rainfallSource' => 'H60B native NetCDF',
            'rainfallThresholdMmPerHour' => 0.2,
            'precipitationAvailable' => $nativeFingerprint !== '',
            'precipitationSource' => $nativeFingerprint !== '' ? 'H60B native NetCDF' : null,
            'precipitationObservationTime' => $nativeFingerprint !== '' ? ($nativeGridObservationTimesByFrame[$time] ?? null) : null,
            'precipitationAgeMinutes' => $nativeFingerprint !== '' ? (int)floor(abs((new DateTimeImmutable($time))->getTimestamp() - (new DateTimeImmutable((string)$nativeGridObservationTimesByFrame[$time]))->getTimestamp()) / 60) : null,
            'nativeGridSha256' => $nativeFingerprint,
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
            (int)($verifiedData['maxZoom'] ?? 0) !== 2 ||
            ($verifiedData['rainfallSource'] ?? '') !== 'H60B native NetCDF' ||
            (float)($verifiedData['rainfallThresholdMmPerHour'] ?? 0.0) !== 0.2 ||
            (bool)($verifiedData['precipitationAvailable'] ?? false) !== ((string)($nativeGridFingerprintsByTime[$verifiedTime] ?? '') !== '') ||
            ($verifiedData['nativeGridSha256'] ?? '') !== (string)($nativeGridFingerprintsByTime[$verifiedTime] ?? '') ||
            ($verifiedData['precipitationObservationTime'] ?? null) !== ($nativeGridObservationTimesByFrame[$verifiedTime] ?? null) ||
            ($verifiedData['precipitationAvailable'] ?? false) !== ((string)($nativeGridFingerprintsByTime[$verifiedTime] ?? '') !== '')) {
            throw new RuntimeException('Location ' . $locationId . ' is missing a valid prepared marker for observed frame ' . $verifiedTime . '.');
        }
        $verifiedPreparedFrames[] = $verifiedTime;
        $verifiedEndpointFrames[] = [
            'time' => $verifiedTime,
            'preparedAt' => (string)($verifiedData['preparedAt'] ?? ''),
            'rainfallSource' => (string)$verifiedData['rainfallSource'],
            'rainfallThresholdMmPerHour' => 0.2,
            'precipitationAvailable' => (bool)$verifiedData['precipitationAvailable'],
            'precipitationSource' => $verifiedData['precipitationSource'] ?? null,
            'precipitationObservationTime' => $verifiedData['precipitationObservationTime'] ?? null,
            'precipitationAgeMinutes' => $verifiedData['precipitationAgeMinutes'] ?? null,
            'nativeGridSha256' => (string)$verifiedData['nativeGridSha256'],
        ];
    }
    $prefetchDiagnostics[$locationId]['preparedFrameCount'] = count($verifiedPreparedFrames);
    $prefetchDiagnostics[$locationId]['verifiedPreparedFrames'] = $verifiedPreparedFrames;

    // Publish the complete frame set as one atomic pointer only after every
    // frame marker and tile footprint has been verified. Public clients keep
    // reading the previous set until this replacement file is renamed in.
    if (count($verifiedEndpointFrames) !== $expectedFrameCount) {
        throw new RuntimeException('Cannot publish an incomplete EUMETSAT frame set for Location ' . $locationId . '.');
    }
    $publishedSetPath = $preparedDir . '/published-set-' . $regionHash . '.json';
    $publishedSetData = [
        'bounds' => $bounds,
        'minZoom' => 2,
        'maxZoom' => 2,
        'cadence' => $scheduleCadence,
        'expectedFrameCount' => $expectedFrameCount,
        'rainfallSource' => 'H60B native NetCDF',
        'rainfallThresholdMmPerHour' => 0.2,
        'frames' => $verifiedEndpointFrames,
        'publishedAt' => gmdate('c'),
    ];
    $publishedSetTmp = $publishedSetPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
    $publishedSetJson = json_encode($publishedSetData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($publishedSetTmp, $publishedSetJson, LOCK_EX) !== strlen($publishedSetJson) ||
        !rename($publishedSetTmp, $publishedSetPath)) {
        @unlink($publishedSetTmp);
        throw new RuntimeException('Could not atomically publish the complete EUMETSAT frame set for Location ' . $locationId . '.');
    }


    $locationProgress['completed_frames'] = count($verifiedPreparedFrames);
    $locationProgress['stage'] = 'verified ' . count($verifiedPreparedFrames) . ' of ' . $expectedFrameCount . ' observed frames (' . ($scheduleCadence === 'approximately-30-minute' ? '30-minute mode' : 'hourly mode') . ')';
    $locationProgress['completed_tiles'] = (int)$locationProgress['total_tiles'];
    $publishTileProgress();
}

// Keep the selected complete set of genuine observed frames required by the map per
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
            str_starts_with($markerEntry->getFilename(), 'animation-') ||
            str_starts_with($markerEntry->getFilename(), 'published-set-')) continue;
        if (!isset($activePreparedMarkers[$markerEntry->getFilename()])) @unlink($markerEntry->getPathname());
    }
}

H60BNativeGridArchive::pruneCache($prefetchCacheRoot, 4);

$locationProgress['downloaded_tiles'] = $downloadedTileRequests;
$locationProgress['downloaded_bytes'] = $downloadedBytes;
$writePrefetchStatus([
    'status' => 'complete',
    'started_at' => $prefetchStartedAt,
    'finished_at' => gmdate('c'),
    'run_type' => PHP_SAPI === 'cli' ? 'scheduled' : 'manual',
    'diagnostics' => $prefetchDiagnostics,
    'progress' => $locationProgress,
]);
