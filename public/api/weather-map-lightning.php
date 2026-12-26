<?php
declare(strict_types=1);

$configPath = __DIR__ . '/../../config/local.php';
if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

// Keep helper state local to this endpoint; global function declarations can
// collide with hosting-level auto-prepend files before the endpoint's try/catch.
$readLightningCache = static function (string $file): ?array {
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if (!is_string($raw)) return null;
    $value = json_decode($raw, true);
    return is_array($value) && isset($value['detections'], $value['generated_at']) &&
        is_array($value['detections']) ? $value : null;
};

// PHP engine fatals bypass Throwable. Log their details server-side and return
// a bounded JSON error so production diagnostics can distinguish them from
// proxy/server failures without exposing filesystem paths or internals.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!is_array($error) || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    error_log(sprintf(
        '[GaugeIQ lightning endpoint] Fatal PHP error (%d): %s in %s:%d',
        (int)$error['type'],
        (string)$error['message'],
        (string)$error['file'],
        (int)$error['line']
    ));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');
    }
    echo json_encode([
        'status' => 'error',
        'feed_status' => 'unavailable',
        'count' => 0,
        'detections' => [],
        'message' => 'Lightning endpoint encountered a fatal PHP error; server error log contains the diagnostic.',
    ], JSON_INVALID_UTF8_SUBSTITUTE);
});

try {
    if (!is_file($configPath)) throw new RuntimeException('GaugeIQ is not installed.');
    $config = require $configPath;
    require_once __DIR__ . '/../../app/Database.php';
    require_once __DIR__ . '/../../app/WeatherMapRegionSettings.php';
    require_once __DIR__ . '/../../app/WeatherMapLightningFilter.php';

    $locationId = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT);
    if ($locationId === null) $locationId = filter_var($_GET['location_id'] ?? null, FILTER_VALIDATE_INT);
    if ($locationId === false || $locationId === null || !in_array($locationId, [1, 2], true)) $locationId = 1;

    $pdo = (new Database($config))->pdo();
    $bounds = WeatherMapRegionSettings::get($pdo, $locationId, $config);
    $cacheRoot = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheRoot === '' || $cacheRoot[0] !== '/') throw new RuntimeException('Invalid weather-map cache directory.');
    $directory = rtrim($cacheRoot, '/') . '/lightning';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Lightning cache directory is unavailable.');
    }

    $cacheFile = $directory . '/latest.json';
    $cacheAge = is_file($cacheFile) ? max(0, time() - (int)filemtime($cacheFile)) : PHP_INT_MAX;

    // Expose only the bounded worker state (never credentials, command output,
    // or filesystem paths) so Admin/browser diagnostics can identify which
    // native refresh stage last succeeded or failed.
    $workerStatusPath = dirname(__DIR__, 2) . '/storage/observed-feed-state/lightning-refresh.json';
    $workerStatusRaw = is_file($workerStatusPath) ? @file_get_contents($workerStatusPath) : false;
    $workerStatusData = is_string($workerStatusRaw) ? json_decode($workerStatusRaw, true) : null;
    $workerStatus = is_array($workerStatusData) ? [
        'status' => (string)($workerStatusData['status'] ?? 'unknown'),
        'stage' => (string)($workerStatusData['stage'] ?? 'unknown'),
        'updated_at' => (string)($workerStatusData['updated_at'] ?? ''),
        'message' => (string)($workerStatusData['message'] ?? ''),
    ] : null;

    // Decode the cached 8 MB feed only when it will actually be served. Keeping
    // an old decoded payload alive while decoding a replacement can multiply
    // memory use on shared PHP hosting and exhaust its request memory limit.
    // Runtime weather acquisition is local-only. GitHub is never a feed source.
    $localOnly = true;
    $localPayload = $readLightningCache($cacheFile);
    $localCoverageIsFresh = false;
    if ($localPayload !== null && !empty($localPayload['source_coverage_end'])) {
        try {
            $localCoverageEnd = new DateTimeImmutable((string)$localPayload['source_coverage_end']);
            $localCoverageAge = time() - $localCoverageEnd->getTimestamp();
            $localCoverageIsFresh = WeatherMapLightningFilter::isFreshCoverageAge($localCoverageAge);
        } catch (Throwable) {
            $localCoverageIsFresh = false;
        }
    }

    // Prefer a fresh cPanel-published observation for its full source-coverage
    // window. The old 120-second file-mtime gate caused the API to ignore a
    // perfectly fresh native feed between cPanel cron runs and fetch GitHub.
    $payload = $localOnly
        ? $localPayload
        : ($localCoverageIsFresh ? $localPayload : null);

    if ($payload === null && $localOnly) {
        throw new RuntimeException('The local observed lightning feed is not available yet.');
    }

    if ($payload === null) {
        throw new RuntimeException('The local observed lightning feed is not available yet; no remote runtime fallback is configured.');
    }

    if (!is_array($payload)) throw new RuntimeException('No observed lightning data is available.');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $coverageEnd = null;
    try {
        if (!empty($payload['source_coverage_end'])) $coverageEnd = new DateTimeImmutable((string)$payload['source_coverage_end']);
    } catch (Throwable) {
        $coverageEnd = null;
    }
    $coverageAge = $coverageEnd instanceof DateTimeImmutable
        ? $now->getTimestamp() - $coverageEnd->getTimestamp()
        : PHP_INT_MAX;
    $coverageIsFresh = WeatherMapLightningFilter::isFreshCoverageAge($coverageAge);
    if ($localOnly && !$coverageIsFresh) {
        throw new RuntimeException('The local observed lightning feed is stale; waiting for a successful cPanel refresh.');
    }
    $feedStatus = $coverageIsFresh ? 'online' : 'delayed';

    $detections = WeatherMapLightningFilter::filter($payload['detections'], $bounds, $now);
    [$west, $south, $east, $north] = WeatherMapLightningFilter::expandedBounds($bounds);
    $response = [
        'status' => 'ok',
        'feed_status' => $feedStatus,
        'source' => 'EUMETSAT MTG-LI observed lightning flashes',
        'generated_at' => $payload['generated_at'],
        'source_coverage_end' => $payload['source_coverage_end'] ?? null,
        'source_age_seconds' => $coverageAge,
        'cache_age_seconds' => is_file($cacheFile) ? max(0, time() - (int)filemtime($cacheFile)) : null,
        'native_worker' => $workerStatus,
        'window_minutes' => 60,
        'location_id' => $locationId,
        'region_bounds' => [$west, $south, $east, $north],
        'count' => count($detections),
        'detections' => $detections,
    ];
    unset($payload, $detections);
    echo json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'feed_status' => 'unavailable',
        'count' => 0,
        'detections' => [],
        'message' => $error->getMessage(),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
}
