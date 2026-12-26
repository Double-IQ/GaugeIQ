<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function rainServerTimelineFail(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        header('Allow: POST');
        rainServerTimelineFail(405, 'Method not allowed.');
    }

    $configPath = __DIR__ . '/../../config/local.php';
    if (!is_file($configPath)) rainServerTimelineFail(503, 'GaugeIQ is not installed.');
    $config = require $configPath;
    if (!is_array($config)) rainServerTimelineFail(503, 'GaugeIQ configuration is invalid.');

    $tokenValue = $config['rain_server_ingest_token'] ?? getenv('GAUGEIQ_RAIN_SERVER_TOKEN');
    $expectedToken = is_string($tokenValue) ? trim($tokenValue) : '';
    $providedToken = trim((string)($_SERVER['HTTP_X_GAUGEIQ_RAIN_TOKEN'] ?? ''));
    if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        rainServerTimelineFail(401, 'Rain-server authentication failed.');
    }

    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 65536) rainServerTimelineFail(413, 'The rolling timeline manifest is too large.');
    $body = file_get_contents('php://input');
    if (!is_string($body) || $body === '' || strlen($body) > 65536) {
        rainServerTimelineFail(400, 'A valid rolling timeline manifest is required.');
    }
    $payload = json_decode($body, true);
    $frames = is_array($payload['frames'] ?? null) ? $payload['frames'] : [];
    if (count($frames) < 1 || count($frames) > 4) {
        rainServerTimelineFail(422, 'The rolling timeline must contain between one and four real cloud frames.');
    }
    if ((int)($payload['intervalSeconds'] ?? 0) !== 3600) {
        rainServerTimelineFail(422, 'The rolling timeline must target one-hour intervals.');
    }

    require_once __DIR__ . '/../../app/H60BNativeGridArchive.php';
    $cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheBase === '' || $cacheBase[0] !== '/') {
        rainServerTimelineFail(500, 'The weather-map cache directory is invalid.');
    }
    $eumetsatRoot = rtrim($cacheBase, '/') . '/eumetsat';
    $archiveDirectory = $eumetsatRoot . '/native/observations';
    $preparedDirectory = $eumetsatRoot . '/prepared';
    if (!is_dir($preparedDirectory) &&
        !mkdir($preparedDirectory, 0750, true) &&
        !is_dir($preparedDirectory)) {
        rainServerTimelineFail(503, 'The prepared weather-map directory is unavailable.');
    }

    $publishedFrames = [];
    $previousEpoch = null;
    foreach ($frames as $frame) {
        if (!is_array($frame)) rainServerTimelineFail(422, 'A rolling timeline frame is invalid.');
        $time = (string)($frame['time'] ?? '');
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\\TH:i:s\\Z',
            $time,
            new DateTimeZone('UTC')
        );
        if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
            rainServerTimelineFail(422, 'Every rolling timeline frame must use an exact UTC timestamp.');
        }
        $epoch = $date->getTimestamp();
        if ($previousEpoch !== null && $previousEpoch - $epoch !== 3600) {
            rainServerTimelineFail(422, 'Rolling timeline frames must be exactly one hour apart and newest-first.');
        }
        $previousEpoch = $epoch;

        $archivePath = $archiveDirectory . '/' . $date->format('Ymd\\THi\\Z') . '.h60b.gz';
        $precipitationAvailable = is_file($archivePath) &&
            H60BNativeGridArchive::validateArchive($archivePath, $time);
        if (($frame['precipitationAvailable'] ?? false) === true && !$precipitationAvailable) {
            rainServerTimelineFail(409, 'An exact-match H60B archive is missing or invalid for ' . $time . '.');
        }
        $publishedFrames[] = [
            'time' => $time,
            'precipitationAvailable' => $precipitationAvailable,
            'precipitationSource' => $precipitationAvailable ? 'H60B native NetCDF' : null,
        ];
    }

    $manifest = [
        'source' => 'GaugeIQ home rain server',
        'intervalSeconds' => 3600,
        'frames' => $publishedFrames,
        'publishedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
    ];
    $path = $preparedDirectory . '/rain-server-timeline.json';
    $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $encoded = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($temporary, $encoded, LOCK_EX) !== strlen($encoded) ||
        !rename($temporary, $path)) {
        @unlink($temporary);
        rainServerTimelineFail(500, 'Could not atomically publish the rolling rain/cloud timeline.');
    }

    echo json_encode([
        'ok' => true,
        'status' => 'published',
        'frameCount' => count($publishedFrames),
        'pairedFrameCount' => count(array_filter(
            $publishedFrames,
            static fn(array $frame): bool => $frame['precipitationAvailable']
        )),
        'frames' => $publishedFrames,
        'publishedAt' => $manifest['publishedAt'],
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('GaugeIQ rain-server timeline publish failed: ' . $error->getMessage());
    rainServerTimelineFail(503, 'The rolling rain/cloud timeline could not be published.');
}
