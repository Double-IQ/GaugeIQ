<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require_once __DIR__ . '/../../app/RainServerLogger.php';

function rainServerIngestFail(int $status, string $message): never
{
    if (!in_array($status, [401, 405], true)) {
        RainServerLogger::log('archive-ingest-failed', ['httpStatus' => $status, 'message' => $message]);
    }
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        header('Allow: POST');
        rainServerIngestFail(405, 'Method not allowed.');
    }

    $configPath = __DIR__ . '/../../config/local.php';
    if (!is_file($configPath)) rainServerIngestFail(503, 'GaugeIQ is not installed.');
    $config = require $configPath;
    if (!is_array($config)) rainServerIngestFail(503, 'GaugeIQ configuration is invalid.');

    // Configure this shared secret in config/local.php and in the home server's
    // private environment file. It is never accepted in the URL or request body.
    $tokenValue = $config['rain_server_ingest_token'] ?? getenv('GAUGEIQ_RAIN_SERVER_TOKEN');
    $expectedToken = is_string($tokenValue) ? trim($tokenValue) : '';
    $providedToken = trim((string)($_SERVER['HTTP_X_GAUGEIQ_RAIN_TOKEN'] ?? ''));
    if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
        rainServerIngestFail(401, 'Rain-server authentication failed.');
    }

    $time = (string)($_GET['time'] ?? '');
    $date = DateTimeImmutable::createFromFormat(
        '!Y-m-d\\TH:i:s\\Z',
        $time,
        new DateTimeZone('UTC')
    );
    if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
        rainServerIngestFail(400, 'An exact UTC observation timestamp is required.');
    }

    $maximumBytes = 100 * 1024 * 1024;
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > $maximumBytes) {
        rainServerIngestFail(413, 'The native H60B archive exceeds the upload limit.');
    }

    require_once __DIR__ . '/../../app/H60BNativeGridArchive.php';
    $cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheBase === '' || $cacheBase[0] !== '/') {
        rainServerIngestFail(500, 'The weather-map cache directory is invalid.');
    }
    $archiveDirectory = rtrim($cacheBase, '/') . '/eumetsat/native/observations';
    if (!is_dir($archiveDirectory) &&
        !mkdir($archiveDirectory, 0750, true) &&
        !is_dir($archiveDirectory)) {
        rainServerIngestFail(503, 'The native H60B archive directory is unavailable.');
    }

    $filename = $date->format('Ymd\\THi\\Z') . '.h60b.gz';
    $targetPath = $archiveDirectory . '/' . $filename;
    $temporaryPath = $targetPath . '.upload-' . bin2hex(random_bytes(8));
    $input = fopen('php://input', 'rb');
    $output = @fopen($temporaryPath, 'xb');
    if ($input === false || $output === false) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        @unlink($temporaryPath);
        rainServerIngestFail(500, 'Could not stage the native H60B archive.');
    }

    $written = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            if ($chunk === false) {
                throw new RuntimeException('The uploaded archive stream could not be read.');
            }
            if ($chunk === '') break;
            $written += strlen($chunk);
            if ($written > $maximumBytes) {
                throw new LengthException('The native H60B archive exceeds the upload limit.');
            }
            $offset = 0;
            $chunkLength = strlen($chunk);
            while ($offset < $chunkLength) {
                $bytes = fwrite($output, substr($chunk, $offset));
                if ($bytes === false || $bytes === 0) {
                    throw new RuntimeException('The staged native H60B archive could not be written.');
                }
                $offset += $bytes;
            }
        }
    } catch (Throwable $error) {
        fclose($input);
        fclose($output);
        @unlink($temporaryPath);
        if ($error instanceof LengthException) {
            rainServerIngestFail(413, 'The native H60B archive exceeds the upload limit.');
        }
        throw $error;
    }
    fclose($input);
    if (!fclose($output) || $written <= 20) {
        @unlink($temporaryPath);
        rainServerIngestFail(400, 'The uploaded native H60B archive is empty or incomplete.');
    }

    if (!H60BNativeGridArchive::validateArchive($temporaryPath, $time)) {
        @unlink($temporaryPath);
        rainServerIngestFail(422, 'The uploaded archive failed exact-time, record and gzip-integrity validation.');
    }

    $newHash = hash_file('sha256', $temporaryPath);
    if (!is_string($newHash)) {
        @unlink($temporaryPath);
        rainServerIngestFail(500, 'Could not fingerprint the validated native H60B archive.');
    }
    if (is_file($targetPath) && H60BNativeGridArchive::validateArchive($targetPath, $time)) {
        $existingHash = hash_file('sha256', $targetPath);
        if (is_string($existingHash) && hash_equals($existingHash, $newHash)) {
            @unlink($temporaryPath);
            RainServerLogger::log('archive-already-present', ['time' => $time, 'sha256' => $newHash]);
            echo json_encode([
                'ok' => true,
                'status' => 'already-present',
                'time' => $time,
                'sha256' => $newHash,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            exit;
        }
    }

    if (!@rename($temporaryPath, $targetPath)) {
        @unlink($temporaryPath);
        rainServerIngestFail(500, 'Could not atomically publish the validated native H60B archive.');
    }
    @chmod($targetPath, 0640);
    RainServerLogger::log('archive-ingested', ['time' => $time, 'bytes' => $written, 'sha256' => $newHash]);

    echo json_encode([
        'ok' => true,
        'status' => 'published',
        'time' => $time,
        'sha256' => $newHash,
        'bytes' => $written,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('GaugeIQ rain-server ingest failed: ' . $error->getMessage());
    rainServerIngestFail(503, 'The native H60B archive could not be accepted.');
}
