<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed.']);
        exit;
    }
    $configPath = __DIR__ . '/../../config/local.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('GaugeIQ is not installed.');
    }
    $config = require $configPath;
    require_once __DIR__ . '/../../app/Database.php';
    $pdo = (new Database($config))->pdo();

    $locationId = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT);
    if ($locationId === false || $locationId === null || !in_array($locationId, [1, 2], true)) {
        $locationId = 1;
    }
    if ($locationId === 2) {
        $enabled = $pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $enabled->execute(['second_location_enabled']);
        if ((string)$enabled->fetchColumn() !== '1') {
            http_response_code(404);
            echo json_encode(['error' => 'The second GaugeIQ location is not enabled.']);
            exit;
        }
    }

    $key = $locationId === 2 ? 'h60b_rain_intelligence_location_2' : 'h60b_rain_intelligence';
    $query = $pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
    $query->execute([$key]);
    $stored = $query->fetchColumn();
    $snapshot = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;
    if (!is_array($snapshot) || !str_starts_with((string)($snapshot['source'] ?? ''), 'EUMETSAT H-SAF H60B')) {
        http_response_code(503);
        echo json_encode([
            'source' => 'EUMETSAT H-SAF H60B',
            'status' => 'not_ready',
            'message' => 'Rain Intelligence is waiting for a complete set of observed H60B frames.',
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $numericRainfallAvailable = ($snapshot['numeric_rainfall_available'] ?? false) === true;
    $freshnessValue = $numericRainfallAvailable
        ? (string)($snapshot['native_observation']['valid_at'] ?? '')
        : '';
    $freshnessTimestamp = strtotime($freshnessValue);
    $fresh = $freshnessTimestamp !== false &&
        $freshnessTimestamp >= time() - 3 * 3600 &&
        $freshnessTimestamp <= time() + 900;
    $status = !$numericRainfallAvailable ? 'not_ready' : ($fresh ? 'ready' : 'stale');
    echo json_encode([
        'source' => $snapshot['source'],
        'measurement_source' => $snapshot['measurement_source'] ?? 'wms_rendered_image',
        'numeric_rainfall_available' => (bool)($snapshot['numeric_rainfall_available'] ?? false),
        'native_observation' => $snapshot['native_observation'] ?? null,
        'status' => $status,
        'updated_at' => $snapshot['updated_at'] ?? null,
        'published_at' => $snapshot['published_at'] ?? null,
        'location_id' => $locationId,
        'frame_count' => $snapshot['frame_count'] ?? 0,
        'wet_frame_count' => $snapshot['wet_frame_count'] ?? 0,
        'frames' => $snapshot['frames'] ?? [],
        'motion' => $snapshot['motion'] ?? null,
        'alert_eligible' => false,
        'method' => $snapshot['method'] ?? null,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('GaugeIQ H60B Rain Intelligence API failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Rain Intelligence is temporarily unavailable.']);
}
