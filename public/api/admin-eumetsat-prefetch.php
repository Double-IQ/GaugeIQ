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
    $state = $readStatus();
    $diagnosticPath = $storage . '/eumetsat-api-diagnostic.json';
    if (is_file($diagnosticPath)) {
        $diagnostic = json_decode((string)file_get_contents($diagnosticPath), true);
        if (is_array($diagnostic)) $state['api_diagnostic'] = $diagnostic;
    }
    $observedFeedsDirectory = $storage . '/observed-feed-state';
    $state['observed_feeds'] = [];
    foreach (['cloud' => 'cloud-refresh.json', 'lightning' => 'lightning-refresh.json'] as $feed => $filename) {
        $feedPath = $observedFeedsDirectory . '/' . $filename;
        $feedStatus = is_file($feedPath) ? json_decode((string)@file_get_contents($feedPath), true) : null;
        $state['observed_feeds'][$feed] = is_array($feedStatus) ? $feedStatus : ['status' => 'idle'];
    }
    eumetsatAdminResponse(200, $state);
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
if ($action === 'flush_all') {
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
            $bounds = WeatherMapRegionSettings::get($pdo, (int)$locationId, $config);
            $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));
            $regionDirectory = $cacheRoot . '/' . $regionHash;
            $deletedTiles = 0;
            $deletedFiles = 0;
            $deletedFrames = 0;

            // Remove every downloaded observation timestamp for this saved region,
            // not just the newest one. Both precipitation and cloud tiles are removed.
            if (is_dir($regionDirectory)) {
                foreach (new DirectoryIterator($regionDirectory) as $frameEntry) {
                    if ($frameEntry->isDot() || !$frameEntry->isDir() || !preg_match('/^\\d{12}$/', $frameEntry->getFilename())) continue;
                    $iterator = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($frameEntry->getPathname(), FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($iterator as $entry) {
                        $path = $entry->getPathname();
                        if ($entry->isDir()) {
                            if (!@rmdir($path)) throw new RuntimeException('Could not remove satellite cache directory: ' . $path);
                        } else {
                            if (!@unlink($path)) throw new RuntimeException('Could not delete satellite cache file: ' . $path);
                            $deletedFiles++;
                            if (str_ends_with($path, '.png')) $deletedTiles++;
                        }
                    }
                    if (!@rmdir($frameEntry->getPathname())) throw new RuntimeException('Could not remove satellite frame directory.');
                    $deletedFrames++;
                }

                // Flush every generated animation generation as well as the
                // two genuine source-observation folders.
                $animationRoot = $regionDirectory . '/animations';
                if (is_dir($animationRoot)) {
                    foreach (new DirectoryIterator($animationRoot) as $generationEntry) {
                        if ($generationEntry->isDot() || !$generationEntry->isDir()) continue;
                        foreach (new DirectoryIterator($generationEntry->getPathname()) as $animationFrameEntry) {
                            if ($animationFrameEntry->isDot() || !$animationFrameEntry->isDir()) continue;
                            $iterator = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator($animationFrameEntry->getPathname(), FilesystemIterator::SKIP_DOTS),
                                RecursiveIteratorIterator::CHILD_FIRST
                            );
                            foreach ($iterator as $entry) {
                                $path = $entry->getPathname();
                                if ($entry->isDir()) {
                                    if (!@rmdir($path)) throw new RuntimeException('Could not remove generated animation directory: ' . $path);
                                } else {
                                    if (!@unlink($path)) throw new RuntimeException('Could not delete generated animation tile: ' . $path);
                                    $deletedFiles++;
                                    if (str_ends_with($path, '.png')) $deletedTiles++;
                                }
                            }
                            if (!@rmdir($animationFrameEntry->getPathname())) {
                                throw new RuntimeException('Could not remove generated animation frame directory.');
                            }
                            $deletedFrames++;
                        }
                        @rmdir($generationEntry->getPathname());
                    }
                    @rmdir($animationRoot);
                }
                @rmdir($regionDirectory);
            }

            // Prepared markers are publication records, not tile data. Remove all
            // markers belonging to this region so no old frame can be advertised.
            $deletedMarkers = 0;
            if (is_dir($preparedDir)) {
                foreach (new DirectoryIterator($preparedDir) as $markerEntry) {
                    if ($markerEntry->isDot() || !$markerEntry->isFile() || $markerEntry->getExtension() !== 'json') continue;
                    $markerData = json_decode((string)@file_get_contents($markerEntry->getPathname()), true);
                    if (is_array($markerData) && ($markerData['bounds'] ?? null) === $bounds) {
                        if (!@unlink($markerEntry->getPathname())) throw new RuntimeException('Could not remove a prepared satellite-frame marker.');
                        $deletedMarkers++;
                    }
                }
            }
            $flushed[] = [
                'location' => $locationId, 'deleted_frames' => $deletedFrames,
                'deleted_tiles' => $deletedTiles, 'deleted_files' => $deletedFiles,
                'deleted_markers' => $deletedMarkers,
            ];
        }

        $state = $readStatus();
        foreach ($locationIds as $locationId) {
            if (isset($state['diagnostics'][$locationId]) && is_array($state['diagnostics'][$locationId])) {
                $state['diagnostics'][$locationId]['preparedFrameCount'] = 0;
                $state['diagnostics'][$locationId]['verifiedPreparedFrames'] = [];
                $state['diagnostics'][$locationId]['animation'] = [
                    'sourceObservations' => 0,
                    'interpolatedFrames' => 0,
                    'publishedFrames' => 0,
                    'generation' => null,
                ];
            }
        }
        $state['progress'] = [
            'completed_tiles' => 0, 'total_tiles' => 0, 'percent' => 0,
            'completed_frames' => 0, 'stage' => 'all selected observed frames flushed',
        ];
        $state['status'] = 'flushed';
        $state['all_frames_flushed_at'] = gmdate('c');
        $state['all_frames_flushed'] = $flushed;
        $deletedTileTotal = array_sum(array_map(static fn(array $item): int => (int)$item['deleted_tiles'], $flushed));
        $deletedFrameTotal = array_sum(array_map(static fn(array $item): int => (int)$item['deleted_frames'], $flushed));
        $deletedMarkerTotal = array_sum(array_map(static fn(array $item): int => (int)$item['deleted_markers'], $flushed));
        $state['message'] = sprintf(
            'All cached satellite frames flushed for %d location(s): %d frame directories, %d PNG tiles and %d prepared markers deleted. Run prefetch to prepare the complete available observed frame set.',
            count($flushed), $deletedFrameTotal, $deletedTileTotal, $deletedMarkerTotal
        );
        $writeStatus($state);
    } finally {
        flock($cacheLock, LOCK_UN);
        fclose($cacheLock);
    }
    // Continue directly into the normal manual prefetch flow. A Flush All
    // operation therefore downloads the complete available observed frame set immediately.
    $action = 'run';
}
if ($action !== 'run') eumetsatAdminResponse(400, ['error' => 'Unknown satellite prefetch action.']);

$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) fclose($lock);
    eumetsatAdminResponse(409, ['error' => 'A satellite prefetch is already running.']);
}

$startedAt = gmdate('c');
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
$skippedBecauseBusy = false;
try {
    ob_start();
    require $root . '/cron/prefetch-eumetsat-observations.php';
    $log = trim((string)ob_get_clean());

    if (str_contains($log, 'EUMETSAT_PREFETCH_SKIPPED_LOCK_BUSY')) {
        // A scheduled run owns the shared lock. Leave its status untouched.
        $skippedBecauseBusy = true;
    } else {
        $cronStatus = $readStatus();
        $locationIds = ['1'];
        $config = require $root . '/config/local.php';
        require_once $root . '/app/Database.php';
        $pdo = (new Database($config))->pdo();
        $second = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
        $second->execute(['second_location_enabled']);
        if ((string)$second->fetchColumn() === '1') $locationIds[] = '2';

        $allLocationsVerified = ($cronStatus['status'] ?? '') === 'complete';
        foreach ($locationIds as $locationId) {
            $locationDiagnostic = $cronStatus['diagnostics'][$locationId] ?? [];
            $expectedFrameCount = (int)($locationDiagnostic['expectedFrameCount'] ?? 0);
            $preparedFrameCount = (int)($locationDiagnostic['preparedFrameCount'] ?? 0);
            if (!in_array($expectedFrameCount, [4, 7], true) ||
                $preparedFrameCount !== $expectedFrameCount) {
                $allLocationsVerified = false;
                break;
            }
        }
        if (!$allLocationsVerified) {
            $failure = (string)($cronStatus['message'] ?? 'The prefetch did not verify the complete selected observed frame set for every configured location.');
            throw new RuntimeException($failure);
        }
        // The cron is the sole authority for completion; never infer success
        // from a single log line or overwrite its verified result.
    }
} catch (Throwable $error) {
    if (ob_get_level() > 0) $log = trim((string)ob_get_clean());
    error_log('GaugeIQ manual EUMETSAT prefetch failed: ' . $error->getMessage());
    $existing = $readStatus();
    $writeStatus(array_merge($existing, [
        'status' => 'failed',
        'started_at' => $existing['started_at'] ?? $startedAt,
        'finished_at' => gmdate('c'),
        'message' => substr($error->getMessage(), 0, 500),
    ]));
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

if ($skippedBecauseBusy && !$respondImmediately) {
    eumetsatAdminResponse(409, ['status' => 'running', 'message' => 'A scheduled satellite prefetch is already running. Its status has been left unchanged.']);
}
if (!$respondImmediately) {
    eumetsatAdminResponse(200, $readStatus());
}
