<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
$path = dirname(__DIR__, 2) . '/storage/eumetsat-prefetch-status.json';
$state = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
if (!is_array($state)) { echo json_encode(['status' => 'idle']); exit; }
$progress = is_array($state['progress'] ?? null) ? $state['progress'] : [];
$rawDiagnostics = is_array($state['diagnostics'] ?? null) ? $state['diagnostics'] : [];
$diagnostics = [];
foreach ([1, 2] as $locationId) {
    // The prefetcher stores each location under its numeric string ID.
    // Keep the old response key names for clients that still consume them,
    // but read the current diagnostic schema and expose independent cloud/rain
    // catalogue freshness and prepared-frame counts.
    $entry = $rawDiagnostics[(string)$locationId] ?? null;
    if (!is_array($entry)) {
        continue;
    }
    $latestByLayer = is_array($entry['latestByLayer'] ?? null) ? $entry['latestByLayer'] : [];
    $diagnostics['h60b_location_' . $locationId] = [
        'status' => (int)($entry['rainfallAvailableFrameCount'] ?? 0) > 0
            ? 'ready'
            : ((int)($entry['preparedFrameCount'] ?? 0) > 0 ? 'unavailable' : 'unknown'),
        'updated_at' => substr((string)($entry['catalogueCheckedAt'] ?? ''), 0, 40),
        'observation_time' => substr((string)($latestByLayer['msg_fes:h60b'] ?? ''), 0, 40),
        'measurement_source' => 'EUMETSAT WMS satellite imagery',
        'cloud_observation_time' => substr((string)($latestByLayer['mtg_fci:clm'] ?? ''), 0, 40),
        'latest_common' => substr((string)($entry['latestCommon'] ?? ''), 0, 40),
        'latest_common_age_minutes' => max(0, (int)($entry['latestCommonAgeMinutes'] ?? 0)),
        'prepared_frame_count' => max(0, (int)($entry['preparedFrameCount'] ?? 0)),
        'rainfall_source' => 'EUMETSAT WMS satellite imagery',
        'rainfall_available_frames' => max(0, (int)($entry['rainfallAvailableFrameCount'] ?? 0)),
    ];
}
echo json_encode([
 'status' => (string)($state['status'] ?? 'idle'),
 'diagnostics' => $diagnostics,
 'finished_at' => (string)($state['finished_at'] ?? ''),
 'started_at' => (string)($state['started_at'] ?? ''),
 'downloaded_tiles' => max(0, (int)($progress['downloaded_tiles'] ?? 0)),
 'total_downloads' => max(0, (int)($progress['total_downloads'] ?? 0)),
 'progress_tiles' => max(0, (int)($progress['downloaded_tile_positions'] ?? $progress['completed_tiles'] ?? 0)),
 'progress_total' => max(0, (int)($progress['total_downloads'] ?? $progress['total_tiles'] ?? 0)),
 'downloaded_bytes' => max(0, (int)($progress['downloaded_bytes'] ?? 0)),
 'message' => substr((string)($state['message'] ?? ''), 0, 250),
 'stage' => substr((string)($progress['stage'] ?? ''), 0, 80)
], JSON_UNESCAPED_SLASHES);
