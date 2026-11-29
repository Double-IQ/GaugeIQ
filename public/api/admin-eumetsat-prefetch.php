<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/AdminAuth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function eumetsatAdminResponse(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if (!AdminAuth::check()) {
    eumetsatAdminResponse(401, ['error' => 'Admin sign-in is required.']);
}

$root = dirname(__DIR__, 2);
$storage = $root . '/storage';
if (!is_dir($storage) && !mkdir($storage, 0750, true) && !is_dir($storage)) {
    eumetsatAdminResponse(503, ['error' => 'GaugeIQ storage is unavailable.']);
}
$statusPath = $storage . '/eumetsat-prefetch-status.json';
$lockPath = $storage . '/eumetsat-prefetch-admin.lock';

$readStatus = static function () use ($statusPath): array {
    if (!is_file($statusPath)) return ['status' => 'idle'];
    $decoded = json_decode((string)file_get_contents($statusPath), true);
    return is_array($decoded) ? $decoded : ['status' => 'idle'];
};
$writeStatus = static function (array $state) use ($statusPath): void {
    $temporary = $statusPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
    $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !rename($temporary, $statusPath)) {
        @unlink($temporary);
        throw new RuntimeException('Could not save the satellite prefetch status.');
    }
};

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'GET') {
    eumetsatAdminResponse(200, $readStatus());
}
if ($method !== 'POST') {
    header('Allow: GET, POST');
    eumetsatAdminResponse(405, ['error' => 'Method not allowed.']);
}

$csrf = (string)($_SERVER['HTTP_X_GAUGEIQ_CSRF'] ?? '');
if (!AdminAuth::verifyCsrf($csrf)) {
    eumetsatAdminResponse(403, ['error' => 'Your admin session expired. Refresh the page and try again.']);
}

$action = (string)($_POST['action'] ?? 'run');
if ($action === 'flush_latest') {
    $config = require $root . '/config/local.php';
    $cacheBase = (string)($config['weather_map_cache']['directory'] ?? ($root . '/storage/weather-map-cache'));
    if ($cacheBase === '' || $cacheBase[0] !== '/') eumetsatAdminResponse(500, ['error' => 'Invalid weather-map cache directory.']);
    $cacheRoot = rtrim($cacheBase, '/') . '/eumetsat';
    if (!is_dir($cacheRoot)) eumetsatAdminResponse(200, ['status' => 'flushed', 'message' => 'No cached satellite frames were found.']);
    $cacheLock = fopen($cacheRoot . '/prefetch.lock', 'c');
    if ($cacheLock === false || !flock($cacheLock, LOCK_EX | LOCK_NB)) {
        if (is_resource($cacheLock)) fclose($cacheLock);
        eumetsatAdminResponse(409, ['error' => 'Cannot flush while a satellite prefetch is running.']);
    }
    try {
        require_once $root . '/app/Database.php';
        require_once $root . '/app/WeatherMapRegionSettings.php';
        $pdo = (new Database($config))->pdo();
        $locationIds = ['1'];
        $stmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
        $stmt->execute(['second_location_enabled']);
        if ((string)$stmt->fetchColumn() === '1') $locationIds[] = '2';
        $flushed = [];
        $preparedDir = $cacheRoot . '/prepared';
        foreach ($locationIds as $locationId) {
            $oldGet = $_GET;
            $_GET = ['location_id' => $locationId];
            ob_start();
            try {
                if (!defined('GAUGEIQ_EUMETSAT_PREFETCH')) define('GAUGEIQ_EUMETSAT_PREFETCH', true);
                require $root . '/public/api/weather-map-frames.php';
                $scheduleJson = (string)ob_get_contents();
            } finally {
                ob_end_clean();
                $_GET = $oldGet;
            }
            $schedule = json_decode($scheduleJson, true);
            $frames = is_array($schedule['frames'] ?? null) ? $schedule['frames'] : [];
            $latestTime = (string)($frames[0]['time'] ?? '');
            if ($latestTime === '') continue;
            $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId);
            $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));
            $marker = $preparedDir . '/' . hash('sha256', $latestTime . '|' . $regionHash) . '.json';
            if (is_file($marker) && @unlink($marker)) $flushed[] = ['location' => $locationId, 'time' => $latestTime];
        }
        $state = $readStatus();
        $state['status'] = 'flushed';
        $state['latest_frame_flushed_at'] = gmdate('c');
        $state['latest_frame_flushed'] = $flushed;
        $state['message'] = count($flushed) ? 'Latest prepared frame invalidated; older frames retained. Run prefetch to rebuild it.' : 'No prepared latest-frame marker was found.';
        $writeStatus($state);
    } finally {
        flock($cacheLock, LOCK_UN);
        fclose($cacheLock);
    }
    eumetsatAdminResponse(200, $readStatus());
}
if ($action !== 'run') eumetsatAdminResponse(400, ['error' => 'Unknown satellite prefetch action.']);

$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) fclose($lock);
    eumetsatAdminResponse(409, ['error' => 'A satellite prefetch is already running.']);
}

$startedAt = gmdate('c');
$writeStatus(['status' => 'running', 'started_at' => $startedAt]);
session_write_close();

$respondImmediately = function_exists('fastcgi_finish_request');
if ($respondImmediately) {
    http_response_code(202);
    echo json_encode(['status' => 'running', 'started_at' => $startedAt], JSON_UNESCAPED_SLASHES);
    fastcgi_finish_request();
}

ignore_user_abort(true);
@set_time_limit(0);
$log = '';
try {
    ob_start();
    require $root . '/cron/prefetch-eumetsat-observations.php';
    $log = trim((string)ob_get_clean());
    if (!str_contains($log, 'EUMETSAT frame prepared:') && !str_contains($log, 'EUMETSAT frame already prepared:')) {
        throw new RuntimeException('The prefetch job did not confirm any prepared frames. It may already be running in the scheduled cron.');
    }
    $cronStatus = $readStatus();
    $writeStatus(array_merge(is_array($cronStatus) ? $cronStatus : [], [
        'status' => 'complete',
        'started_at' => $startedAt,
        'finished_at' => gmdate('c'),
        'run_type' => 'manual',
        'message' => $log !== '' ? substr($log, 0, 1200) : '',
    ]));
} catch (Throwable $error) {
    if (ob_get_level() > 0) $log = trim((string)ob_get_clean());
    error_log('GaugeIQ manual EUMETSAT prefetch failed: ' . $error->getMessage());
    $writeStatus([
        'status' => 'failed',
        'started_at' => $startedAt,
        'finished_at' => gmdate('c'),
        'message' => substr($error->getMessage(), 0, 500),
    ]);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

if (!$respondImmediately) {
    eumetsatAdminResponse(200, $readStatus());
}
