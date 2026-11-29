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
