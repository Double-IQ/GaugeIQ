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
require_once __DIR__ . '/../app/EumetsatRainfallTileRenderer.php';
require_once __DIR__ . '/../app/EumetsatRainfallTileSet.php';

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

require_once __DIR__ . '/../app/ObservedFeedWorkerRunner.php';
require_once __DIR__ . '/../app/EumetsatCloudTileRenderer.php';

$prefetchStartedAt = gmdate('c');
$logDirectory = dirname(__DIR__) . '/storage/logs';
if (!is_dir($logDirectory) && !@mkdir($logDirectory, 0750, true) && !is_dir($logDirectory)) {
    throw new RuntimeException('Could not create EUMETSAT prefetch log directory.');
}
$prefetchLogPath = $logDirectory . '/eumetsat-prefetch.log';
$prefetchHadErrors = false;
$writePrefetchLog = static function (string $event, array $context = []) use ($prefetchLogPath, $prefetchStartedAt, &$prefetchHadErrors): void {
    $prefetchHadErrors = true;
    $entry = [
        'timestamp' => gmdate('c'),
        'run_started_at' => $prefetchStartedAt,
        'event' => $event,
        'context' => $context,
    ];
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (is_string($line)) {
        @file_put_contents($prefetchLogPath, $line . "\n", FILE_APPEND | LOCK_EX);
    }
};


$writePrefetchStage = static function (string $stage, array $context = []) use ($prefetchLogPath): void {
    $timestamp = gmdate('Y-m-d\TH:i:s\Z');
    $details = $context === [] ? '' : ' | ' . (string)json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $line = '[' . $timestamp . '] [RAIN] [OK] ' . $stage . $details . "\n";
    @file_put_contents($prefetchLogPath, $line, FILE_APPEND | LOCK_EX);
};
$writePrefetchPostDownloadStage = static function (string $stage, array $context = []) use ($prefetchLogPath): void {
    $timestamp = gmdate('Y-m-d\TH:i:s\Z');
    $details = $context === [] ? '' : ' | ' . (string)json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $line = '[' . $timestamp . '] [RAIN] [POST-DOWNLOAD] ' . $stage . $details . "\n";
    @file_put_contents($prefetchLogPath, $line, FILE_APPEND | LOCK_EX);
};
$writePrefetchSection = static function (string $section) use ($prefetchLogPath): void {
    $line = "\n========== RAIN | " . $section . " | " . gmdate('Y-m-d\TH:i:s\Z') . " ==========\n";
    @file_put_contents($prefetchLogPath, $line, FILE_APPEND | LOCK_EX);
};

// Start cloud and lightning acquisition concurrently. Each worker selects,
// validates and publishes its own feed; one worker's failure cannot prevent
// the other from starting or completing.
putenv('GAUGEIQ_WEATHER_MAP_CACHE=' . $cacheBase);
$workerResults = ObservedFeedWorkerRunner::runMany(dirname(__DIR__), [
    ['script' => __DIR__ . '/refresh-lightning-native-local.sh', 'label' => 'MTG-LI lightning'],
    ['script' => __DIR__ . '/refresh-cloud-native-local.sh', 'label' => 'MTG-FCI cloud'],
]);
foreach ($workerResults as $workerLabel => $workerSucceeded) {
    if (!$workerSucceeded) $writePrefetchLog('feed_worker_failed', ['worker' => $workerLabel]);
}
putenv('GAUGEIQ_WEATHER_MAP_CACHE');

// Cloud-frame publication is independent of the optional rainfall overlay.

$statusPath = dirname(__DIR__) . '/storage/eumetsat-prefetch-status.json';
$statusDir = dirname($statusPath);
if (!is_dir($statusDir)) @mkdir($statusDir, 0750, true);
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
register_shutdown_function(static function () use ($statusPath, $prefetchStartedAt, $writePrefetchStatus, $writePrefetchLog): void {
    $current = is_file($statusPath) ? json_decode((string)@file_get_contents($statusPath), true) : null;
    $last = error_get_last();
    if (is_array($current) && ($current['status'] ?? '') === 'running') {
        $message = $last ? (string)$last['message'] : 'Prefetch ended before completion.';
        $writePrefetchStatus([
            'status' => 'failed', 'started_at' => $prefetchStartedAt, 'finished_at' => gmdate('c'),
            'run_type' => $current['run_type'] ?? 'scheduled',
            'message' => $message,
            'diagnostics' => $current['diagnostics'] ?? [],
            'progress' => $current['progress'] ?? null,
        ]);
        $writePrefetchLog('run_failed', [
            'message' => $message,
            'file' => $last['file'] ?? null,
            'line' => $last['line'] ?? null,
            'progress' => $current['progress'] ?? null,
        ]);
    }
});
// Build a cloud-only overlay from the EUMETSAT classification mask and
// Natural Colour Enhanced RGB. Clear land and sea are both fully transparent;
// cloud pixels retain their real satellite RGB and share one opacity control.
$recolourCloudMask = static function (string $png, ?string $satellitePng, int $z, int $tileX, int $tileY): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng') ||
        (is_string($satellitePng) && !function_exists('imagecopyresampled'))) return null;
    $source = @imagecreatefromstring($png);
    $satellite = is_string($satellitePng) ? @imagecreatefromstring($satellitePng) : false;
    if ($source === false || (is_string($satellitePng) && $satellite === false)) {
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
    // Preserve the Natural Colour Enhanced RGB values exactly as supplied. No solar-position
    // calculation or nighttime brightness lift is applied to cloud pixels.
    $world = 20037508.342789244;
    $tileCount = 1 << $z;
    $tileSpan = (2.0 * $world) / $tileCount;
    $tileWest = -$world + $tileX * $tileSpan;
    for ($py = 0; $py < $height; $py++) {
        for ($px = 0; $px < $width; $px++) {
            $mask = imagecolorsforindex($source, imagecolorat($source, $px, $py));
            if ($mask['alpha'] >= 127) continue;
            $r = $mask['red']; $g = $mask['green']; $b = $mask['blue'];
            // EUMETSAT clear-land and clear-water classes are green and blue.
            // Leave both transparent so the basemap remains visible underneath.
            $isLegacyRecolouredLand = abs($r - 76) <= 3 && abs($g - 145) <= 3 && abs($b - 91) <= 3;
            $isLegacyRecolouredWater = abs($r - 7) <= 3 && abs($g - 24) <= 3 && abs($b - 52) <= 3;
            $isClearLand = ($g > 150 && $g > ($r * 2) && $g > ($b * 2)) || $isLegacyRecolouredLand;
            $isClearWater = ($b > 150 && $b > ($r * 2) && $b > ($g * 2)) || $isLegacyRecolouredWater;
            if ($isClearLand || $isClearWater) continue;

            // The classification mask remains authoritative for cloud presence.
            // Keep the source RGB unchanged, including naturally dark night pixels.
            if ($satellite !== false) {
                $sat = imagecolorsforindex($satellite, imagecolorat($satellite, $px, $py));
                $red = (float)$sat['red'];
                $green = (float)$sat['green'];
                $blue = (float)$sat['blue'];
            } else {
                imagedestroy($source);
                imagedestroy($target);
                return null;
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
    if ($satellite !== false) imagedestroy($satellite);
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
    if (!($last['png'] ?? null)) {
        $writePrefetchLog('tile_request_failed', [
            'http_status' => $last['status'] ?? 0,
            'content_type' => $last['type'] ?? '',
            'attempts' => $last['attempts'] ?? 0,
            'error' => $last['error'] ?? '',
            'response_sample' => $last['sample'] ?? '',
            'url_host' => (string)(parse_url($url, PHP_URL_HOST) ?: ''),
            'url_path' => (string)(parse_url($url, PHP_URL_PATH) ?: ''),
        ]);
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
    ob_start();
    try {
        require __DIR__ . '/../public/api/weather-map-frames.php';
        $json = (string)ob_get_contents();
    } finally {
        ob_end_clean();
        $_GET = $oldGet;
    }
    $schedule = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $scheduleCadence = (string)($schedule['cadence'] ?? '');
    $expectedFrameCount = in_array($scheduleCadence, ['approximately-hourly', 'approximately-30-minute', 'approximately-hourly-fallback'], true)
        ? count(is_array($schedule['frames'] ?? null) ? $schedule['frames'] : [])
        : 0;
    if (!is_array($schedule['frames'] ?? null) || $expectedFrameCount < 1 ||
        $expectedFrameCount > 4 || count($schedule['frames']) !== $expectedFrameCount) {
        $reason = is_array($schedule) ? trim((string)($schedule['error'] ?? '')) : '';
        throw new RuntimeException('The EUMETSAT API did not return the expected complete observed frame set for Location ' . $locationId . '.' . ($reason !== '' ? ' ' . $reason : ''));
    }
    // Rainfall is an independent WMS image feed. Match metadata is supplied by
    // the frames API using the closest unused observation within one hour.
    $writePrefetchStage('frame_schedule_selected', ['location_id' => $locationId, 'frame_count' => $expectedFrameCount, 'cadence' => $scheduleCadence]);
    $rainCandidateTimeByFrame = [];
    $rainObservationTimeByFrame = [];
    $rainAgeMinutesByFrame = [];
    $rainFallbackTimeByFrame = [];
    $rainFallbackAgeMinutesByFrame = [];
    $rainTileStatsByFrame = [];
    printf("EUMETSAT rainfall WMS prefetch started: Location %s, %d selected cloud frame(s).\n", $locationId, count($schedule['frames']));
    foreach ($schedule['frames'] as $scheduledFrame) {
        $cloudTime = (string)($scheduledFrame['time'] ?? '');
        $rainTime = (string)($scheduledFrame['precipitationObservationTime'] ?? '');
        $rainDate = $rainTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $rainTime, new DateTimeZone('UTC'))
            : false;
        $cloudDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cloudTime, new DateTimeZone('UTC'));
        $candidateValid = (bool)($scheduledFrame['precipitationAvailable'] ?? false) &&
            $rainDate instanceof DateTimeImmutable && $cloudDate instanceof DateTimeImmutable &&
            $rainDate->format('Y-m-d\TH:i:s\Z') === $rainTime &&
            abs($rainDate->getTimestamp() - $cloudDate->getTimestamp()) <= 3600;
        $candidateTime = $candidateValid ? $rainTime : null;
        $candidateAge = $candidateValid ? (int)floor(abs($rainDate->getTimestamp() - $cloudDate->getTimestamp()) / 60) : null;

        // Keep the previous prepared rainfall observation if it is still within
        // the one-hour matching window. A failed refresh must not blank a good
        // rainfall overlay while cloud frames continue to publish.
        $previousMarkerPath = $prefetchCacheRoot . '/prepared/' . hash('sha256', $cloudTime . '|' . $regionHash) . '.json';
        $previousMarkerJson = is_file($previousMarkerPath) ? file_get_contents($previousMarkerPath) : false;
        $previousMarker = is_string($previousMarkerJson) ? json_decode($previousMarkerJson, true) : null;
        $previousRainTime = is_array($previousMarker) &&
            ($previousMarker['rainfallSource'] ?? '') === 'EUMETSAT WMS satellite imagery' &&
            ($previousMarker['precipitationSource'] ?? null) === 'EUMETSAT WMS satellite imagery' &&
            (bool)($previousMarker['precipitationAvailable'] ?? false)
            ? (string)($previousMarker['precipitationObservationTime'] ?? '')
            : '';
        $previousRainDate = $previousRainTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $previousRainTime, new DateTimeZone('UTC'))
            : false;
        $fallbackValid = $previousRainDate instanceof DateTimeImmutable &&
            $cloudDate instanceof DateTimeImmutable &&
            $previousRainDate->format('Y-m-d\TH:i:s\Z') === $previousRainTime &&
            abs($previousRainDate->getTimestamp() - $cloudDate->getTimestamp()) <= 3600;
        $fallbackTime = $fallbackValid ? $previousRainTime : null;
        $fallbackAge = $fallbackValid ? (int)floor(abs($previousRainDate->getTimestamp() - $cloudDate->getTimestamp()) / 60) : null;
        // If the previous marker points at the same candidate, it cannot be
        // treated as an independent fallback when that candidate itself fails.
        if ($candidateTime !== null && $fallbackTime === $candidateTime) {
            $fallbackTime = null;
            $fallbackAge = null;
        }

        $rainCandidateTimeByFrame[$cloudTime] = $candidateTime;
        $rainFallbackTimeByFrame[$cloudTime] = $fallbackTime;
        $rainFallbackAgeMinutesByFrame[$cloudTime] = $fallbackAge;
        $rainObservationTimeByFrame[$cloudTime] = $candidateTime ?? $fallbackTime;
        $rainAgeMinutesByFrame[$cloudTime] = $candidateAge ?? $fallbackAge;
        $rainTileStatsByFrame[$cloudTime] = ['cached' => 0, 'fetched' => 0, 'published' => 0, 'verified' => 0];
        if (is_string($rainObservationTimeByFrame[$cloudTime])) {
            printf("EUMETSAT rainfall selected: Location %s, cloud frame %s, rain observation %s (%d min offset, %s).\n",
                $locationId, $cloudTime, $rainObservationTimeByFrame[$cloudTime],
                (int)($rainAgeMinutesByFrame[$cloudTime] ?? 0),
                $candidateTime !== null ? 'catalogue match' : 'retained last-good fallback');
        } else {
            printf("EUMETSAT rainfall skipped: Location %s, cloud frame %s, no precipitation observation within 60 minutes.\n",
                $locationId, $cloudTime);
        }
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
        "EUMETSAT catalogue Location %s: MTG-FCI cloud latest %s; precipitation latest %s; latest common %s (%s min old).\n",
        $locationId,
        (string)($latestByLayer['mtg_fci:clm'] ?? 'unknown'),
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
    // A retained fallback is usable only when its entire previously published
    // tile footprint is still present and carries matching WMS provenance.
    // The fallback is not downloaded again: it is the last-good immutable tile set.
    foreach ($schedule['frames'] as $fallbackFrame) {
        $fallbackCloudTime = (string)($fallbackFrame['time'] ?? '');
        $fallbackRainTime = $rainFallbackTimeByFrame[$fallbackCloudTime] ?? null;
        if (!is_string($fallbackRainTime) || $fallbackRainTime === '') continue;
        $fallbackCloudDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $fallbackCloudTime, new DateTimeZone('UTC'));
        $fallbackRainDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $fallbackRainTime, new DateTimeZone('UTC'));
        $fallbackPaths = [];
        if ($fallbackCloudDate instanceof DateTimeImmutable && $fallbackRainDate instanceof DateTimeImmutable) {
            foreach ($tileCoverage as $fallbackCoverage) {
                $fallbackZoom = (int)$fallbackCoverage['zoom'];
                for ($fallbackX = (int)$fallbackCoverage['xMin']; $fallbackX <= (int)$fallbackCoverage['xMax']; $fallbackX++) {
                    for ($fallbackY = (int)$fallbackCoverage['yMin']; $fallbackY <= (int)$fallbackCoverage['yMax']; $fallbackY++) {
                        $fallbackPaths[] = $prefetchCacheRoot . '/' . $regionHash . '/' . $fallbackCloudDate->format('YmdHi') .
                            '/precipitation/' . $fallbackRainDate->format('YmdHi') . '/' . $fallbackZoom . '/' . $fallbackX . '/' . $fallbackY . '.png';
                    }
                }
            }
        }
        if (!EumetsatRainfallTileSet::isComplete($fallbackPaths, $fallbackRainTime, 1024)) {
            $rainFallbackTimeByFrame[$fallbackCloudTime] = null;
            $rainFallbackAgeMinutesByFrame[$fallbackCloudTime] = null;
            if (!is_string($rainCandidateTimeByFrame[$fallbackCloudTime] ?? null)) {
                $rainObservationTimeByFrame[$fallbackCloudTime] = null;
                $rainAgeMinutesByFrame[$fallbackCloudTime] = null;
            }
            printf("EUMETSAT rainfall fallback rejected: Location %s, cloud frame %s; cached last-good tile set is incomplete.\n",
                $locationId, $fallbackCloudTime);
        }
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

    // Decode the native MTG-FCI CLM NetCDF product once per frame and region.
    // The generated mask PNGs are temporary sources for the existing cloud/RGB
    // recolouring pipeline; no WMS cloud-mask request is made.
    $cloudNativeRoot = dirname(__DIR__) . '/tools/mtg-cloud/native/linux-x86_64';
    $cloudDecoder = $cloudNativeRoot . '/bin/decode_fci_cloud';
    if (!is_file($cloudDecoder)) throw new RuntimeException('Packaged native MTG-FCI cloud decoder is missing.');
    if (!is_executable($cloudDecoder) && !@chmod($cloudDecoder, 0755)) {
        throw new RuntimeException('Native MTG-FCI cloud decoder is not executable.');
    }
    if (!is_file($cloudNativeRoot . '/proj-data/proj.db')) {
        throw new RuntimeException('Native MTG-FCI cloud PROJ database is missing.');
    }
    $previousLdLibraryPath = (string)(getenv('LD_LIBRARY_PATH') ?: '');
    $cloudLdLibraryPath = $cloudNativeRoot . '/lib' . ($previousLdLibraryPath !== '' ? ':' . $previousLdLibraryPath : '');
    putenv('LD_LIBRARY_PATH=' . $cloudLdLibraryPath);
    putenv('PROJ_LIB=' . $cloudNativeRoot . '/proj-data');
    putenv('PROJ_DATA=' . $cloudNativeRoot . '/proj-data');

    $nativeCloudTempRoot = rtrim(sys_get_temp_dir(), '/') . '/gaugeiq-fci-cloud-' . bin2hex(random_bytes(6));
    if (!mkdir($nativeCloudTempRoot, 0700, true) && !is_dir($nativeCloudTempRoot)) {
        throw new RuntimeException('Could not create temporary MTG-FCI cloud decode directory.');
    }
    $nativeCloudCleanupRoot = $nativeCloudTempRoot;
    register_shutdown_function(static function () use ($nativeCloudCleanupRoot): void {
        if (!is_dir($nativeCloudCleanupRoot)) return;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($nativeCloudCleanupRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) @rmdir($entry->getPathname());
            else @unlink($entry->getPathname());
        }
        @rmdir($nativeCloudCleanupRoot);
    });

    $nativeCloudMaskPathsByFrame = [];
    foreach ($schedule['frames'] as $nativeFrame) {
        $nativeTime = (string)($nativeFrame['time'] ?? '');
        $nativeProductPath = (string)($nativeFrame['cloudProductPath'] ?? '');
        if ($nativeTime === '' || $nativeProductPath === '' || !is_file($nativeProductPath) || filesize($nativeProductPath) < 1) {
            throw new RuntimeException('Selected MTG-FCI frame is missing its validated NetCDF product.');
        }
        $frameTempRoot = $nativeCloudTempRoot . '/' . preg_replace('/[^0-9]/', '', $nativeTime);
        $tileListPath = $frameTempRoot . '/tiles.txt';
        $nativeOutputRoot = $frameTempRoot . '/mask';
        if (!mkdir($frameTempRoot, 0700, true) && !is_dir($frameTempRoot)) {
            throw new RuntimeException('Could not create per-frame native cloud staging directory.');
        }
        $tileList = fopen($tileListPath, 'wb');
        if ($tileList === false) throw new RuntimeException('Could not create native cloud tile list.');
        foreach ($tileCoverage as $coverage) {
            $zoom = (int)$coverage['zoom'];
            for ($tileX = (int)$coverage['xMin']; $tileX <= (int)$coverage['xMax']; $tileX++) {
                for ($tileY = (int)$coverage['yMin']; $tileY <= (int)$coverage['yMax']; $tileY++) {
                    fwrite($tileList, $zoom . ' ' . $tileX . ' ' . $tileY . PHP_EOL);
                }
            }
        }
        fclose($tileList);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([$cloudDecoder, $nativeProductPath, $tileListPath, $nativeOutputRoot], $descriptors, $pipes, dirname(__DIR__));
        if (!is_resource($process)) throw new RuntimeException('Could not start native MTG-FCI cloud decoder.');
        fclose($pipes[0]);
        $decoderOutput = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $decoderError = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $decoderExitCode = proc_close($process);
        if ($decoderExitCode !== 0) {
            throw new RuntimeException('Native MTG-FCI cloud decoder failed for ' . $nativeTime . ': ' . trim((string)$decoderError));
        }

        $nativeCloudMaskPathsByFrame[$nativeTime] = [];
        foreach ($tileCoverage as $coverage) {
            $zoom = (int)$coverage['zoom'];
            for ($tileX = (int)$coverage['xMin']; $tileX <= (int)$coverage['xMax']; $tileX++) {
                for ($tileY = (int)$coverage['yMin']; $tileY <= (int)$coverage['yMax']; $tileY++) {
                    $tileKey = $zoom . '/' . $tileX . '/' . $tileY;
                    $maskPath = $nativeOutputRoot . '/' . $zoom . '/' . $tileX . '/' . $tileY . '.bin';
                    $maskBytes = is_file($maskPath) ? file_get_contents($maskPath) : false;
                    if (!is_string($maskBytes)) throw new RuntimeException('Native MTG-FCI cloud mask tile is missing: ' . $tileKey);
                    $maskPng = EumetsatCloudTileRenderer::maskToPng($maskBytes);
                    if (!is_string($maskPng)) throw new RuntimeException('Native MTG-FCI cloud mask PNG conversion failed: ' . $tileKey);
                    $pngDirectory = $frameTempRoot . '/png/' . $zoom . '/' . $tileX;
                    if (!is_dir($pngDirectory) && !mkdir($pngDirectory, 0700, true) && !is_dir($pngDirectory)) {
                        throw new RuntimeException('Could not create native cloud PNG staging directory.');
                    }
                    $pngPath = $pngDirectory . '/' . $tileY . '.png';
                    if (file_put_contents($pngPath, $maskPng, LOCK_EX) !== strlen($maskPng)) {
                        throw new RuntimeException('Could not save native MTG-FCI cloud mask PNG.');
                    }
                    $nativeCloudMaskPathsByFrame[$nativeTime][$tileKey] = $pngPath;
                }
            }
        }
        printf("Native MTG-FCI cloud mask decoded for %s: %s", $nativeTime, trim((string)$decoderOutput) . PHP_EOL);
    }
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
    // separate Natural Colour Enhanced RGB request is part of that tile, not another tile.
    $downloadedTileRequests = 0;
    $downloadedBytes = 0;
    $totalDownloadRequests = 0;
    foreach ($schedule['frames'] as $progressFrame) {
        $progressTime = (string)($progressFrame['time'] ?? '');
        $totalDownloadRequests += $tilesPerFramePerLayer * (is_string($rainObservationTimeByFrame[$progressTime] ?? null) ? 2 : 1);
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
    $rainFailedByTime = [];

    // PASS 1: download missing WMS rainfall, cloud masks and matching Natural Colour Enhanced RGB.
    // Cloud tiles are never published as flat-grey mask-only substitutes.
    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z') !== $time) {
            throw new RuntimeException('Invalid observed frame timestamp.');
        }
        $cloudObservationTime = (string)($frame['cloudObservationTime'] ?? $time);
        $naturalColourObservationTime = trim((string)($frame['naturalColourObservationTime'] ?? ''));
        // If no separate RGB match exists, request Natural Colour at the
        // cloud observation timestamp. Never publish a flat-grey mask.
        if ($naturalColourObservationTime === '') $naturalColourObservationTime = $cloudObservationTime;
        $cloudObservationDate = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cloudObservationTime, new DateTimeZone('UTC'));
        $naturalColourObservationDate = $naturalColourObservationTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $naturalColourObservationTime, new DateTimeZone('UTC'))
            : false;
        if (!$cloudObservationDate instanceof DateTimeImmutable ||
            ($naturalColourObservationTime !== '' &&
                (!$naturalColourObservationDate instanceof DateTimeImmutable ||
                 $naturalColourObservationDate->format('Y-m-d\TH:i:s\Z') !== $naturalColourObservationTime ||
                 abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) > 600))) {
            throw new RuntimeException('Selected MTG-FCI cloud frame has invalid cloud observation metadata.');
        }
        $frameWork[$time] = [
            'date' => $date,
            'content_changed' => false,
            'cloud_satellite_complete' => true,
            'cloudSource' => 'MTG-FCI CLM NetCDF',
            'cloudObservationTime' => $cloudObservationTime,
            'cloudProductId' => (string)($frame['cloudProductId'] ?? ''),
            'naturalColourObservationTime' => $naturalColourObservationTime !== '' ? $naturalColourObservationTime : null,
            'naturalColourAgeMinutes' => $naturalColourObservationDate instanceof DateTimeImmutable
                ? (int)floor(abs($date->getTimestamp() - $naturalColourObservationDate->getTimestamp()) / 60)
                : null,
        ];

        foreach (['precipitation' => 'msg_fes:h60b', 'cloud_cover' => null] as $variable => $layer) {
            if ($variable === 'precipitation' && !is_string($rainObservationTimeByFrame[$time] ?? null)) continue;
            foreach ($tileCoverage as $coverage) {
                $z = (int)$coverage['zoom'];
                $count = 1 << $z;
                for ($x = (int)$coverage['xMin']; $x <= (int)$coverage['xMax']; $x++) {
                    for ($y = (int)$coverage['yMin']; $y <= (int)$coverage['yMax']; $y++) {
                        if ($variable === 'precipitation' && isset($rainFailedByTime[$time])) continue;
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
                        $frameCacheDirectory = $regionCacheRoot . '/' . $date->format('YmdHi');
                        $rainObservationTime = (string)($rainObservationTimeByFrame[$time] ?? '');
                        if ($variable === 'precipitation') {
                            $rainDateForPath = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $rainObservationTime, new DateTimeZone('UTC'));
                            if (!$rainDateForPath instanceof DateTimeImmutable) continue;
                            $directory = $frameCacheDirectory . '/precipitation/' . $rainDateForPath->format('YmdHi') . '/' . $z . '/' . $x;
                        } else {
                            $directory = $frameCacheDirectory . '/cloud_cover/' . $z . '/' . $x;
                        }
                        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
                            throw new RuntimeException('Could not create EUMETSAT tile cache directory.');
                        }
                        $path = $directory . '/' . $y . '.png';
                        $cloudColourMarker = $path . '.cloud-colour-v18';
                        $cloudColourMarkerValue = 'fci-netcdf-v1:' . $cloudObservationTime . ':product:' .
                            substr(hash('sha256', (string)($frame['cloudProductId'] ?? '')), 0, 12) .
                            ':natural-colour-enhanced-v1:rgb:' . $naturalColourObservationTime;
                        $precipitationColourMarker = $path . '.precip-colour-v2';
                        $rainObservationTime = (string)($rainObservationTimeByFrame[$time] ?? '');
                        $expectedTilePixels = 1024;
                        clearstatcache(true, $path);
                        $cachedImageSize = is_file($path) ? @getimagesize($path) : false;
                        $cachedTileReady = is_file($path) && filesize($path) > 8 &&
                            file_get_contents($path, false, null, 0, 8) === "\x89PNG\r\n\x1a\n" &&
                            is_array($cachedImageSize) &&
                            (int)$cachedImageSize[0] === $expectedTilePixels &&
                            (int)$cachedImageSize[1] === $expectedTilePixels &&
                            ($variable !== 'cloud_cover' || (
                                is_file($cloudColourMarker) &&
                                trim((string)@file_get_contents($cloudColourMarker)) === $cloudColourMarkerValue
                            )) &&
                            ($variable !== 'precipitation' || (
                                is_file($precipitationColourMarker) &&
                                trim((string)@file_get_contents($precipitationColourMarker)) === 'wms-v2:' . $rainObservationTime
                            ));

                        if ($variable === 'precipitation' && $cachedTileReady) $rainTileStatsByFrame[$time]['cached']++;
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

                            if (!$rawValid($rawPath, $expectedTilePixels)) {
                                if ($variable === 'cloud_cover') {
                                    $tileKey = $z . '/' . $x . '/' . $y;
                                    $nativeMaskPath = $nativeCloudMaskPathsByFrame[$time][$tileKey] ?? null;
                                    $rawPng = is_string($nativeMaskPath) && is_file($nativeMaskPath)
                                        ? file_get_contents($nativeMaskPath)
                                        : false;
                                    if (!is_string($nativeMaskPath) || !is_file($nativeMaskPath) ||
                                        !is_string($rawPng) || !$rawValid($nativeMaskPath, $expectedTilePixels)) {
                                        throw new RuntimeException('Native MTG-FCI cloud mask PNG is missing or invalid for ' . $time . ' ' . $tileKey . '.');
                                    }
                                    $rawTmp = $rawPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                    if (file_put_contents($rawTmp, $rawPng, LOCK_EX) !== strlen($rawPng) || !rename($rawTmp, $rawPath)) {
                                        @unlink($rawTmp);
                                        throw new RuntimeException('Could not stage native MTG-FCI cloud mask PNG.');
                                    }
                                } else {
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
                                    'time' => $variable === 'precipitation' ? $rainObservationTime : $time,
                                ];
                                $url = 'https://view.eumetsat.int/geoserver/ows?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
                                $fetchResult = $fetchEumetsatPng($url);
                                $rawPng = $fetchResult['png'] ?? null;
                                $status = (int)($fetchResult['status'] ?? 0);
                                $type = (string)($fetchResult['type'] ?? '');
                                $error = (string)($fetchResult['error'] ?? '');
                                if (!is_string($rawPng)) {
                                    $signature = 'no-valid-png-after-' . (int)($fetchResult['attempts'] ?? 0) . '-attempts';
                                    $message = 'EUMETSAT prefetch rejected ' . $variable . ' tile ' . $z . '/' . $x . '/' . $y .
                                        ' (HTTP ' . $status . ', content-type ' . ($type !== '' ? $type : 'unknown') .
                                        ', ' . $signature . ')' .
                                        ($error !== '' ? '; cURL: ' . $error : '') .
                                        (!empty($fetchResult['sample']) ? '; response: ' . $fetchResult['sample'] : '');
                                    if ($variable === 'precipitation') {
                                        $rainFailedByTime[$time] = true;
                                        $rainObservationTimeByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                                            ? ($rainFallbackTimeByFrame[$time] ?? null)
                                            : null;
                                        $rainAgeMinutesByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                                            ? ($rainFallbackAgeMinutesByFrame[$time] ?? null)
                                            : null;
                                        printf("EUMETSAT rainfall error: %s Rainfall skipped for this frame; cloud publication continues.\n", $message);
                                        error_log($message . ' Rainfall skipped for this frame; cloud publication continues.');
                                        continue;
                                    }
                                    throw new RuntimeException($message);
                                }
                                $rawTmp = $rawPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($rawTmp, $rawPng, LOCK_EX) !== strlen($rawPng) || !rename($rawTmp, $rawPath)) {
                                    @unlink($rawTmp);
                                    if ($variable === 'precipitation') {
                                        $rainFailedByTime[$time] = true;
                                        $rainObservationTimeByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                                            ? ($rainFallbackTimeByFrame[$time] ?? null)
                                            : null;
                                        $rainAgeMinutesByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                                            ? ($rainFallbackAgeMinutesByFrame[$time] ?? null)
                                            : null;
                                        printf("EUMETSAT rainfall error: Could not stage WMS tile for frame %s; cloud publication continues.\n", $time);
                                        error_log('Could not stage EUMETSAT rainfall tile; cloud publication continues for ' . $time . '.');
                                        continue;
                                    }
                                    throw new RuntimeException('Could not save raw EUMETSAT source tile.');
                                }
                                if ($variable === 'precipitation') $rainTileStatsByFrame[$time]['fetched']++;
                                }
                            }

                            $satelliteRawMarker = $satelliteRawPath . '.time';
                            $satelliteRawReady = $naturalColourObservationTime !== '' &&
                                $rawValid($satelliteRawPath, $expectedTilePixels) &&
                                is_file($satelliteRawMarker) &&
                                trim((string)@file_get_contents($satelliteRawMarker)) === 'natural-colour-enhanced-v1:' . $naturalColourObservationTime;
                            if ($variable === 'cloud_cover' && !$satelliteRawReady) {
                                $satellitePng = $fetchCloudSatellitePng($naturalColourObservationTime, $z, $x, $y);
                                if ($satellitePng === null) {
                                    throw new RuntimeException('Natural Colour Enhanced RGB unavailable for cloud tile ' . $time . ' ' . $z . '/' . $x . '/' . $y . '; preserving the previous complete cloud set.');
                                }
                                $satelliteTmp = $satelliteRawPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                if (file_put_contents($satelliteTmp, $satellitePng, LOCK_EX) !== strlen($satellitePng) || !rename($satelliteTmp, $satelliteRawPath)) {
                                    @unlink($satelliteTmp);
                                    throw new RuntimeException('Could not save raw Natural Colour Enhanced RGB tile.');
                                }
                                $satelliteMarkerTmp = $satelliteRawMarker . '.' . bin2hex(random_bytes(5)) . '.tmp';
                                $satelliteMarkerValue = 'natural-colour-enhanced-v1:' . $naturalColourObservationTime;
                                if (file_put_contents($satelliteMarkerTmp, $satelliteMarkerValue, LOCK_EX) !== strlen($satelliteMarkerValue) ||
                                    !rename($satelliteMarkerTmp, $satelliteRawMarker)) {
                                    @unlink($satelliteMarkerTmp);
                                    throw new RuntimeException('Could not publish Natural Colour Enhanced source timestamp marker.');
                                }
                            }

                            $recolourWork[] = [
                                'time' => $time, 'variable' => $variable, 'path' => $path,
                                'raw_path' => $rawPath, 'satellite_raw_path' => $satelliteRawPath,
                                'satellite_raw_marker' => $satelliteRawMarker,
                                'cloud_colour_marker' => $cloudColourMarker,
                                'cloud_colour_marker_value' => $cloudColourMarkerValue,
                                'natural_colour_observation_time' => $naturalColourObservationTime,
                                'rain_observation_time' => $rainObservationTime,
                                'time_string' => $cloudObservationTime, 'z' => $z, 'x' => $x, 'y' => $y,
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

    $writePrefetchStage('rain-and-cloud-source-downloads_completed', ['location_id' => $locationId, 'downloaded_tile_requests' => $downloadedTileRequests, 'downloaded_bytes' => $downloadedBytes, 'rain_tile_stats' => $rainTileStatsByFrame]);
    $writePrefetchSection('POST-DOWNLOAD PROCESSING STARTED');
    $cloudRecolourWorkCount = count(array_filter($recolourWork, static fn(array $item): bool => ($item['variable'] ?? '') === 'cloud_cover'));
    $rainRecolourWorkCount = count(array_filter($recolourWork, static fn(array $item): bool => ($item['variable'] ?? '') === 'precipitation'));
    $writePrefetchPostDownloadStage('source downloads finished', [
        'location_id' => $locationId,
        'downloaded_tile_requests' => $downloadedTileRequests,
        'downloaded_bytes' => $downloadedBytes,
        'cloud_tile_work_items' => $cloudRecolourWorkCount,
        'rain_tile_work_items' => $rainRecolourWorkCount,
        'rain_tile_stats' => $rainTileStatsByFrame,
    ]);
    $writePrefetchPostDownloadStage('starting local cloud-mask and rainfall tile processing', [
        'location_id' => $locationId,
        'work_items' => count($recolourWork),
        'cloud_tiles' => $cloudRecolourWorkCount,
        'rain_tiles' => $rainRecolourWorkCount,
    ]);
    $recolourCompletedByVariable = ['cloud_cover' => 0, 'precipitation' => 0];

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

    foreach ($recolourWork as $work) {
        $time = $work['time'];
        $variable = $work['variable'];
        $path = $work['path'];
        $z = (int)$work['z']; $x = (int)$work['x']; $y = (int)$work['y'];
        if ($variable === 'precipitation' && isset($rainFailedByTime[$time])) {
            @unlink($work['raw_path']);
            continue;
        }
        if ($variable === 'precipitation') {
            $rawPng = is_file($work['raw_path']) ? file_get_contents($work['raw_path']) : false;
            if (!is_string($rawPng) || substr($rawPng, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                $rainFailedByTime[$time] = true;
                $rainObservationTimeByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackTimeByFrame[$time] ?? null)
                    : null;
                $rainAgeMinutesByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackAgeMinutesByFrame[$time] ?? null)
                    : null;
                printf("EUMETSAT rainfall error: staged raw WMS PNG invalid for frame %s; cloud publication continues.\n", $time);
                error_log('Staged raw rainfall WMS PNG is invalid for ' . $time . '; cloud publication continues.');
                continue;
            }
            $recoloured = EumetsatRainfallTileRenderer::recolourPng($rawPng);
            if ($recoloured === null) {
                $rainFailedByTime[$time] = true;
                $rainObservationTimeByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackTimeByFrame[$time] ?? null)
                    : null;
                $rainAgeMinutesByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackAgeMinutesByFrame[$time] ?? null)
                    : null;
                printf("EUMETSAT rainfall error: WMS recolouring failed for frame %s; cloud publication continues.\n", $time);
                error_log('EUMETSAT rainfall WMS recolouring failed for ' . $time . '; cloud publication continues.');
                continue;
            }
        } else {
            $rawPng = is_file($work['raw_path']) ? file_get_contents($work['raw_path']) : false;
            if (!is_string($rawPng) || substr($rawPng, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                throw new RuntimeException('Staged raw cloud source PNG is missing or invalid for ' . $time . ' ' . $z . '/' . $x . '/' . $y . '.');
            }
            $satellitePng = null;
            $naturalColourTime = (string)($work['natural_colour_observation_time'] ?? '');
            $satelliteMarkerPath = (string)($work['satellite_raw_marker'] ?? '');
            if ($naturalColourTime !== '' && $satelliteMarkerPath !== '' &&
                is_file($satelliteMarkerPath) &&
                trim((string)@file_get_contents($satelliteMarkerPath)) === 'natural-colour-enhanced-v1:' . $naturalColourTime) {
                $candidateSatellitePng = is_file($work['satellite_raw_path'])
                    ? file_get_contents($work['satellite_raw_path'])
                    : false;
                if (is_string($candidateSatellitePng) && substr($candidateSatellitePng, 0, 8) === "\x89PNG\r\n\x1a\n") {
                    $satellitePng = $candidateSatellitePng;
                }
            }
            $recoloured = $recolourCloudMask($rawPng, $satellitePng, $z, $x, $y);
            if ($recoloured === null) {
                throw new RuntimeException('Cloud tile recolouring failed for ' . $time . ' tile ' . $z . '/' . $x . '/' . $y . '; refusing to publish an unprocessed cloud mask.');
            }
        }

        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($tmp, $recoloured, LOCK_EX) !== strlen($recoloured) || !rename($tmp, $path)) {
            @unlink($tmp);
            if ($variable === 'precipitation') {
                $rainFailedByTime[$time] = true;
                $rainObservationTimeByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackTimeByFrame[$time] ?? null)
                    : null;
                $rainAgeMinutesByFrame[$time] = ($rainCandidateTimeByFrame[$time] ?? null) !== null
                    ? ($rainFallbackAgeMinutesByFrame[$time] ?? null)
                    : null;
                printf("EUMETSAT rainfall error: could not store WMS tile for frame %s; cloud publication continues.\n", $time);
                error_log('Could not atomically store rainfall WMS tile for ' . $time . '; cloud publication continues.');
                continue;
            }
            throw new RuntimeException('Could not atomically store recoloured EUMETSAT observation tile.');
        }
        // The earlier cache-read pass may have cached a negative stat result for
        // this path. Clear PHP's per-request stat cache after the atomic rename so
        // the verification pass sees the newly published PNG, not that stale miss.
        clearstatcache(true, $path);
        $recolourCompletedByVariable[$variable] = ($recolourCompletedByVariable[$variable] ?? 0) + 1;
        if ($variable === 'precipitation') {
            $rainTileStatsByFrame[$time]['published']++;
            file_put_contents($path . '.precip-colour-v2', 'wms-v2:' . (string)$work['rain_observation_time'], LOCK_EX);
            @unlink($path . '.precip-netcdf-v1');
        } else {
            $cloudMarkerPath = (string)$work['cloud_colour_marker'];
            $cloudMarkerValue = (string)$work['cloud_colour_marker_value'];
            $cloudMarkerTmp = $cloudMarkerPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
            if (file_put_contents($cloudMarkerTmp, $cloudMarkerValue, LOCK_EX) !== strlen($cloudMarkerValue) ||
                !rename($cloudMarkerTmp, $cloudMarkerPath)) {
                @unlink($cloudMarkerTmp);
                throw new RuntimeException('Could not atomically publish native FCI cloud tile provenance.');
            }
        }
        @unlink($work['raw_path']);
        @unlink($work['satellite_raw_path']);
        if (isset($work['satellite_raw_marker'])) @unlink($work['satellite_raw_marker']);
        $locationProgress['frame'] = $time;
        $locationProgress['layer'] = $variable;
        $locationProgress['tile'] = $z . '/' . $x . '/' . $y;
        $locationProgress['completed_tiles'] = (int)$locationProgress['completed_tiles'] + 1;
        $locationProgress['recoloured_tiles'] = (int)$locationProgress['completed_tiles'];
        $publishTileProgress();
    }

    $writePrefetchPostDownloadStage('cloud-mask and rainfall tile processing completed', [
        'location_id' => $locationId,
        'work_items' => count($recolourWork),
        'cloud_tiles_completed' => $recolourCompletedByVariable['cloud_cover'],
        'rain_tiles_completed' => $recolourCompletedByVariable['precipitation'],
        'rain_tile_stats' => $rainTileStatsByFrame,
    ]);

    // Verify every frame only after the complete recolouring pass has finished.
    $writePrefetchPostDownloadStage('starting cloud and precipitation tile verification', [
        'location_id' => $locationId,
        'frame_count' => $expectedFrameCount,
        'tile_coverage' => $tileCoverage,
        'rain_observation_times' => $rainObservationTimeByFrame,
    ]);
    foreach ($schedule['frames'] as $frame) {
        $time = (string)($frame['time'] ?? '');
        $date = $frameWork[$time]['date'];
        $frameContentChanged = (bool)$frameWork[$time]['content_changed'];
        $cloudSatelliteComplete = (bool)$frameWork[$time]['cloud_satellite_complete'];
        foreach (['precipitation', 'cloud_cover'] as $verifyVariable) {
            if ($verifyVariable === 'precipitation' && !is_string($rainObservationTimeByFrame[$time] ?? null)) continue;
            foreach ($tileCoverage as $coverage) {
                $verifyZoom = (int)$coverage['zoom'];
                for ($verifyX = (int)$coverage['xMin']; $verifyX <= (int)$coverage['xMax']; $verifyX++) {
                    for ($verifyY = (int)$coverage['yMin']; $verifyY <= (int)$coverage['yMax']; $verifyY++) {
                        $verifyFrameDirectory = $prefetchCacheRoot . '/' . $regionHash . '/' . $date->format('YmdHi');
                        if ($verifyVariable === 'precipitation') {
                            $verifyRainTime = (string)($rainObservationTimeByFrame[$time] ?? '');
                            $verifyRainDate = $verifyRainTime !== ''
                                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $verifyRainTime, new DateTimeZone('UTC'))
                                : false;
                            if (!$verifyRainDate instanceof DateTimeImmutable) continue;
                            $verifyPath = $verifyFrameDirectory . '/precipitation/' . $verifyRainDate->format('YmdHi') .
                                '/' . $verifyZoom . '/' . $verifyX . '/' . $verifyY . '.png';
                        } else {
                            $verifyPath = $verifyFrameDirectory . '/cloud_cover/' . $verifyZoom . '/' . $verifyX . '/' . $verifyY . '.png';
                        }
                        $expectedVerifyPixels = 1024;
                        clearstatcache(true, $verifyPath);
                        $signature = is_file($verifyPath) && (int)(filesize($verifyPath) ?: 0) > 8
                            ? file_get_contents($verifyPath, false, null, 0, 8)
                            : false;
                        $size = is_file($verifyPath) ? @getimagesize($verifyPath) : false;
                        if ($verifyVariable === 'precipitation' && $signature === "\x89PNG\r\n\x1a\n" && is_array($size) &&
                            (int)$size[0] === $expectedVerifyPixels && (int)$size[1] === $expectedVerifyPixels) {
                            $rainTileStatsByFrame[$time]['verified']++;
                        }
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
        $cloudStyleVersion = $cloudSatelliteComplete ? 18 : 0;
        $previousMarker = $previousFrameMarkers[$time] ?? null;
        $rainObservationTime = $rainObservationTimeByFrame[$time] ?? null;
        $rainAgeMinutes = $rainAgeMinutesByFrame[$time] ?? null;
        $rainAvailable = is_string($rainObservationTime) && $rainObservationTime !== '';
        $cloudSource = (string)$frameWork[$time]['cloudSource'];
        $cloudObservationTime = (string)$frameWork[$time]['cloudObservationTime'];
        $cloudProductId = (string)$frameWork[$time]['cloudProductId'];
        $naturalColourObservationTime = trim((string)($frameWork[$time]['naturalColourObservationTime'] ?? ''));
        if ($naturalColourObservationTime === '') $naturalColourObservationTime = null;
        $naturalColourAgeMinutes = $frameWork[$time]['naturalColourAgeMinutes'];
        $previousMarkerMatches = is_array($previousMarker) &&
            ($previousMarker['time'] ?? '') === $time &&
            ($previousMarker['bounds'] ?? null) === $bounds &&
            (int)($previousMarker['minZoom'] ?? 0) === 2 &&
            (int)($previousMarker['maxZoom'] ?? 0) === 2 &&
            (int)($previousMarker['cloudStyleVersion'] ?? 0) === $cloudStyleVersion &&
            ($previousMarker['cloudSource'] ?? '') === $cloudSource &&
            ($previousMarker['cloudObservationTime'] ?? '') === $cloudObservationTime &&
            ($previousMarker['cloudProductId'] ?? '') === $cloudProductId &&
            ($previousMarker['naturalColourObservationTime'] ?? null) === $naturalColourObservationTime &&
            ($naturalColourAgeMinutes === null
                ? ($previousMarker['naturalColourAgeMinutes'] ?? null) === null
                : (int)($previousMarker['naturalColourAgeMinutes'] ?? -1) === $naturalColourAgeMinutes) &&
            ($previousMarker['rainfallSource'] ?? '') === 'EUMETSAT WMS satellite imagery' &&
            (float)($previousMarker['rainfallThresholdMmPerHour'] ?? 0.0) === 0.2 &&
            (bool)($previousMarker['precipitationAvailable'] ?? false) === $rainAvailable &&
            ($previousMarker['precipitationObservationTime'] ?? null) === $rainObservationTime &&
            (int)($previousMarker['precipitationAgeMinutes'] ?? -1) === ($rainAgeMinutes ?? -1) &&
            !empty($previousMarker['preparedAt']);
        $preparedAt = !$frameContentChanged && $previousMarkerMatches
            ? (string)$previousMarker['preparedAt']
            : gmdate('c');
        $markerData = [
            'time' => $time, 'bounds' => $bounds, 'preparedAt' => $preparedAt,
            'minZoom' => 2, 'maxZoom' => 2, 'cloudStyleVersion' => $cloudStyleVersion,
            'cloudSource' => $cloudSource,
            'cloudObservationTime' => $cloudObservationTime,
            'cloudProductId' => $cloudProductId,
            'naturalColourObservationTime' => $naturalColourObservationTime,
            'naturalColourAgeMinutes' => $naturalColourAgeMinutes,
            'rainfallSource' => 'EUMETSAT WMS satellite imagery',
            'rainfallThresholdMmPerHour' => 0.2,
            'precipitationAvailable' => $rainAvailable,
            'precipitationSource' => $rainAvailable ? 'EUMETSAT WMS satellite imagery' : null,
            'precipitationObservationTime' => $rainObservationTime,
            'precipitationAgeMinutes' => $rainAgeMinutes,
        ];
        $tmp = $marker . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $encoded = json_encode($markerData, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $encoded, LOCK_EX) !== strlen($encoded) || !rename($tmp, $marker)) {
            @unlink($tmp);
            throw new RuntimeException('Could not publish EUMETSAT prepared-frame marker.');
        }

        // Retain only the rainfall observation referenced by the newly
        // published frame marker. This removes partial failed attempts and
        // stale alternatives without touching the previous good set early.
        $rainFrameRoot = $regionCacheRoot . '/' . $date->format('YmdHi') . '/precipitation';
        $activeRainDate = is_string($rainObservationTime) && $rainObservationTime !== ''
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $rainObservationTime, new DateTimeZone('UTC'))
            : false;
        $activeRainDirectory = $activeRainDate instanceof DateTimeImmutable ? $activeRainDate->format('YmdHi') : '';
        if (is_dir($rainFrameRoot)) {
            foreach (new DirectoryIterator($rainFrameRoot) as $rainDirectoryEntry) {
                if ($rainDirectoryEntry->isDot() || !$rainDirectoryEntry->isDir() ||
                    $rainDirectoryEntry->getFilename() === $activeRainDirectory) continue;
                $staleRainIterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($rainDirectoryEntry->getPathname(), FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($staleRainIterator as $staleRainEntry) {
                    if ($staleRainEntry->isDir()) @rmdir($staleRainEntry->getPathname());
                    else @unlink($staleRainEntry->getPathname());
                }
                @rmdir($rainDirectoryEntry->getPathname());
            }
        }
        if (is_string($rainObservationTime)) {
            $rainStats = $rainTileStatsByFrame[$time] ?? ['cached' => 0, 'fetched' => 0, 'published' => 0, 'verified' => 0];
            printf("EUMETSAT rainfall result: Location %s, cloud frame %s, rain %s, cached=%d, fetched=%d, published=%d, verified=%d, status=%s.\n",
                $locationId, $time, $rainObservationTime,
                $rainStats['cached'], $rainStats['fetched'], $rainStats['published'], $rainStats['verified'],
                isset($rainFailedByTime[$time]) ? 'failed; last-good fallback retained when available' : 'ready');
        } else {
            printf("EUMETSAT rainfall result: Location %s, cloud frame %s, unavailable; cloud frame published without rain.\n",
                $locationId, $time);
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
            ($verifiedData['cloudSource'] ?? '') !== 'MTG-FCI CLM NetCDF' ||
            trim((string)($verifiedData['cloudObservationTime'] ?? '')) === '' ||
            trim((string)($verifiedData['cloudProductId'] ?? '')) === '' ||
            (($verifiedData['naturalColourObservationTime'] ?? null) !== null &&
                trim((string)$verifiedData['naturalColourObservationTime']) === '') ||
            ($verifiedData['rainfallSource'] ?? '') !== 'EUMETSAT WMS satellite imagery' ||
            (float)($verifiedData['rainfallThresholdMmPerHour'] ?? 0.0) !== 0.2 ||
            (bool)($verifiedData['precipitationAvailable'] ?? false) !== is_string($rainObservationTimeByFrame[$verifiedTime] ?? null) ||
            ($verifiedData['precipitationObservationTime'] ?? null) !== ($rainObservationTimeByFrame[$verifiedTime] ?? null) ||
            (int)($verifiedData['precipitationAgeMinutes'] ?? -1) !== ($rainAgeMinutesByFrame[$verifiedTime] ?? -1)) {
            throw new RuntimeException('Location ' . $locationId . ' is missing a valid prepared marker for observed frame ' . $verifiedTime . '.');
        }
        $verifiedPreparedFrames[] = $verifiedTime;
        $verifiedEndpointFrames[] = [
            'time' => $verifiedTime,
            'preparedAt' => (string)($verifiedData['preparedAt'] ?? ''),
            'cloudSource' => (string)$verifiedData['cloudSource'],
            'cloudStyleVersion' => (int)$verifiedData['cloudStyleVersion'],
            'cloudObservationTime' => (string)$verifiedData['cloudObservationTime'],
            'cloudProductId' => (string)$verifiedData['cloudProductId'],
            'naturalColourObservationTime' => $verifiedData['naturalColourObservationTime'] ?? null,
            'naturalColourAgeMinutes' => $verifiedData['naturalColourAgeMinutes'] ?? null,
            'rainfallSource' => (string)$verifiedData['rainfallSource'],
            'rainfallThresholdMmPerHour' => 0.2,
            'precipitationAvailable' => (bool)$verifiedData['precipitationAvailable'],
            'precipitationSource' => $verifiedData['precipitationSource'] ?? null,
            'precipitationObservationTime' => $verifiedData['precipitationObservationTime'] ?? null,
            'precipitationAgeMinutes' => $verifiedData['precipitationAgeMinutes'] ?? null,
        ];
    }
    $prefetchDiagnostics[$locationId]['preparedFrameCount'] = count($verifiedPreparedFrames);
    $prefetchDiagnostics[$locationId]['verifiedPreparedFrames'] = $verifiedPreparedFrames;

    $writePrefetchPostDownloadStage('frame_tile_verification_completed', [
        'location_id' => $locationId,
        'verified_frame_count' => count($verifiedPreparedFrames),
        'expected_frame_count' => $expectedFrameCount,
        'verified_frame_times' => $verifiedPreparedFrames,
        'rain_tile_stats' => $rainTileStatsByFrame,
    ]);

    $writePrefetchPostDownloadStage('all frame tiles verified; publishing complete frame set', ['location_id' => $locationId, 'frame_count' => count($verifiedEndpointFrames)]);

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
        'cloudSource' => 'MTG-FCI CLM NetCDF',
        'rainfallSource' => 'EUMETSAT WMS satellite imagery',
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


    $writePrefetchPostDownloadStage('published_frame_set', ['location_id' => $locationId, 'published_set' => basename($publishedSetPath), 'frame_count' => count($verifiedPreparedFrames), 'rain_tile_stats' => $rainTileStatsByFrame]);
    $writePrefetchSection('POST-DOWNLOAD PROCESSING COMPLETED');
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
        $frameTime = $frameDate ? $frameDate->format('Y-m-d\TH:i:s\Z') : '';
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
if (!$prefetchHadErrors) {
$successLine = json_encode([
    'timestamp' => gmdate('c'),
    'message' => 'EUMETSAT prefetch process completed successfully',
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
@file_put_contents($prefetchLogPath, $successLine . "\n", FILE_APPEND | LOCK_EX);
}
