<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../../app/RainServerLogger.php';

function rainServerStatusFail(int $status, string $message): never
{
    if (!in_array($status, [401, 405], true)) {
        RainServerLogger::log('home-sync-status-rejected', ['httpStatus' => $status, 'message' => $message]);
    }
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        header('Allow: POST');
        rainServerStatusFail(405, 'Method not allowed.');
    }

    $configPath = __DIR__ . '/../../config/local.php';
    if (!is_file($configPath)) rainServerStatusFail(503, 'GaugeIQ is not installed.');
    $config = require $configPath;
    if (!is_array($config)) rainServerStatusFail(503, 'GaugeIQ configuration is invalid.');

    $tokenValue = $config['rain_server_ingest_token'] ?? getenv('GAUGEIQ_RAIN_SERVER_TOKEN');
    $expectedToken = is_string($tokenValue) ? trim($tokenValue) : '';
    $providedToken = trim((string)($_SERVER['HTTP_X_GAUGEIQ_RAIN_TOKEN'] ?? ''));
    if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        rainServerStatusFail(401, 'Rain-server authentication failed.');
    }

    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 16384) rainServerStatusFail(413, 'The rain-server status report is too large.');
    $body = file_get_contents('php://input');
    if (!is_string($body) || $body === '' || strlen($body) > 16384) {
        rainServerStatusFail(400, 'A valid rain-server status report is required.');
    }
    $payload = json_decode($body, true);
    if (!is_array($payload) || ($payload['status'] ?? null) !== 'failed') {
        rainServerStatusFail(422, 'Only a failed home-server sync status can be reported.');
    }

    $phase = trim((string)($payload['phase'] ?? 'unknown'));
    $message = trim((string)($payload['message'] ?? ''));
    $exitCode = filter_var($payload['exitCode'] ?? null, FILTER_VALIDATE_INT);
    if ($phase === '' || strlen($phase) > 100 || strlen($message) > 1000 ||
        $exitCode === false || $exitCode === null || $exitCode === 0) {
        rainServerStatusFail(422, 'The sync phase, failure message and non-zero exit code are required.');
    }

    RainServerLogger::log('home-sync-failed', [
        'phase' => $phase,
        'message' => $message,
        'exitCode' => $exitCode,
    ]);
    echo json_encode(['ok' => true, 'logged' => true], JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    error_log('GaugeIQ rain-server status report failed: ' . $error->getMessage());
    rainServerStatusFail(503, 'The rain-server status report could not be recorded.');
}
