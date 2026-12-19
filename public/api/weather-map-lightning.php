<?php
declare(strict_types=1);

$configPath = __DIR__ . '/../../config/local.php';
if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

try {
    if (!is_file($configPath)) throw new RuntimeException('GaugeIQ is not installed.');
    $config = require $configPath;
    require_once __DIR__ . '/../../app/Database.php';
    require_once __DIR__ . '/../../app/WeatherMapRegionSettings.php';

    $locationId = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT);
    if ($locationId === null) {
        $locationId = filter_var($_GET['location_id'] ?? null, FILTER_VALIDATE_INT);
    }
    if ($locationId === false || $locationId === null || !in_array($locationId, [1, 2], true)) {
        $locationId = 1;
    }

    $pdo = (new Database($config))->pdo();
    $bounds = WeatherMapRegionSettings::get($pdo, $locationId, $config);
    [$west, $south, $east, $north] = $bounds;

    $cacheRoot = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheRoot === '' || $cacheRoot[0] !== '/') throw new RuntimeException('Invalid weather-map cache directory.');
    $directory = rtrim($cacheRoot, '/') . '/lightning';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Lightning cache directory is unavailable.');
    }

    $cacheFile = $directory . '/latest.json';
    $lock = fopen($cacheFile . '.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Could not lock the lightning cache.');

    try {
        $payload = null;
        $stalePayload = null;
        if (is_file($cacheFile)) {
            $cached = file_get_contents($cacheFile);
            if (is_string($cached)) {
                $decodedCache = json_decode($cached, true);
                if (is_array($decodedCache) && isset($decodedCache['detections'], $decodedCache['generated_at'])) {
                    $stalePayload = $decodedCache;
                    if ((time() - (int)filemtime($cacheFile)) < 120) $payload = $decodedCache;
                }
            }
        }

        if (!is_array($payload) || !isset($payload['detections'], $payload['generated_at'])) {
            $url = 'https://raw.githubusercontent.com/Double-IQ/GaugeIQ/lightning-data/data/latest.json';
            $ch = curl_init($url);
            if ($ch === false) throw new RuntimeException('Could not initialise the lightning feed request.');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'GaugeIQ-Lightning/1.0',
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $body = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if (!is_string($body) || $httpCode !== 200) {
                if (is_array($stalePayload)) {
                    $payload = $stalePayload;
                } else {
                    throw new RuntimeException('The observed lightning feed is temporarily unavailable.' . ($curlError !== '' ? ' ' . $curlError : ''));
                }
            }
            $freshPayload = is_string($body) && $httpCode === 200 ? json_decode($body, true) : null;
            if ($freshPayload !== null) {
                if (!is_array($freshPayload) || !isset($freshPayload['detections'], $freshPayload['generated_at']) ||
                    !is_array($freshPayload['detections'])) {
                    if (is_array($stalePayload)) {
                        $payload = $stalePayload;
                    } else {
                        throw new RuntimeException('The observed lightning feed returned an invalid data document.');
                    }
                } else {
                    $temporary = $cacheFile . '.tmp';
                    if (file_put_contents($temporary, $body, LOCK_EX) === false || !rename($temporary, $cacheFile)) {
                        @unlink($temporary);
                        throw new RuntimeException('Could not cache the observed lightning feed.');
                    }
                    $payload = $freshPayload;
                }
            }
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $coverageEnd = null;
    try {
        if (!empty($payload['source_coverage_end'])) {
            $coverageEnd = new DateTimeImmutable((string)$payload['source_coverage_end']);
        }
    } catch (Throwable) {
        $coverageEnd = null;
    }
    $coverageAge = $coverageEnd instanceof DateTimeImmutable
        ? $now->getTimestamp() - $coverageEnd->getTimestamp()
        : PHP_INT_MAX;
    $feedStatus = ($coverageAge <= 1200 && $coverageAge >= -120) ? 'online' : 'delayed';

    // Add a 50 km edge buffer so flashes just outside the visible frame are not clipped.
    $centreLatitude = ($south + $north) / 2.0;
    $latitudeBuffer = 50.0 / 111.32;
    $longitudeBuffer = 50.0 / (111.32 * max(0.1, cos(deg2rad($centreLatitude))));
    $west = max(-180.0, $west - $longitudeBuffer);
    $east = min(180.0, $east + $longitudeBuffer);
    $south = max(-85.0, $south - $latitudeBuffer);
    $north = min(85.0, $north + $latitudeBuffer);

    $detections = [];
    foreach ($payload['detections'] as $detection) {
        if (!is_array($detection) || !isset($detection['time'], $detection['latitude'], $detection['longitude'])) continue;
        if (!is_numeric($detection['latitude']) || !is_numeric($detection['longitude'])) continue;
        $latitude = (float)$detection['latitude'];
        $longitude = (float)$detection['longitude'];
        if ($latitude < $south || $latitude > $north || $longitude < $west || $longitude > $east) continue;
        try {
            $stamp = new DateTimeImmutable((string)$detection['time']);
        } catch (Throwable) {
            continue;
        }
        $age = $now->getTimestamp() - $stamp->getTimestamp();
        if ($age < -60 || $age > 1800) continue;
        $detections[] = $detection;
    }

    echo json_encode([
        'status' => 'ok',
        'feed_status' => $feedStatus,
        'source' => 'EUMETSAT MTG-LI observed lightning flashes',
        'generated_at' => $payload['generated_at'],
        'source_coverage_end' => $payload['source_coverage_end'] ?? null,
        'window_minutes' => 30,
        'location_id' => $locationId,
        'region_bounds' => [$west, $south, $east, $north],
        'count' => count($detections),
        'detections' => $detections,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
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
