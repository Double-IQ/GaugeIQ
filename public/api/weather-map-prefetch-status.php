<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
$path = dirname(__DIR__, 2) . '/storage/eumetsat-prefetch-status.json';
$state = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
if (!is_array($state)) { echo json_encode(['status' => 'idle']); exit; }
$progress = is_array($state['progress'] ?? null) ? $state['progress'] : [];
echo json_encode([
 'status' => (string)($state['status'] ?? 'idle'),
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
