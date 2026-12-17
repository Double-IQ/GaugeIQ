<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

try {
    $configPath = __DIR__ . '/../../config/local.php';
    if (!is_file($configPath)) {
        http_response_code(503);
        echo json_encode(['error' => 'GaugeIQ is not installed.']);
        exit;
    }
    $config = require $configPath;
    require_once __DIR__ . '/../../app/AdminAuth.php';
    AdminAuth::startSession();
    if (!AdminAuth::check()) {
        http_response_code(401);
        echo json_encode(['error' => 'Sign in to GaugeIQ Admin to view rain-confirmation diagnostics.']);
        exit;
    }

    require_once __DIR__ . '/../../app/Database.php';
    $pdo = (new Database($config))->pdo();
    $locationId = filter_input(INPUT_GET, 'location', FILTER_VALIDATE_INT);
    $locationId = $locationId === false || $locationId === null ? 1 : $locationId;
    if (!in_array($locationId, [1, 2], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Location must be 1 or 2.']);
        exit;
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

    $key = $locationId === 2 ? 'rain_confirmation_location_2' : 'rain_confirmation';
    $query = $pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
    $query->execute([$key]);
    $stored = $query->fetchColumn();
    $payload = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;
    if (!is_array($payload)) {
        http_response_code(404);
        echo json_encode(['error' => 'No weighted rain-confirmation snapshot is available yet.']);
        exit;
    }

    echo json_encode([
        'status' => 'ready',
        'location_id' => $locationId,
        'updated_at' => $payload['updated_at'] ?? null,
        'assessment' => $payload,
        'note' => 'Diagnostic only. The weighted evidence score is not a probability of rain and does not replace the live Rain Radar.',
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('GaugeIQ rain-confirmation diagnostic API failed: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Rain-confirmation diagnostics are temporarily unavailable.']);
}
