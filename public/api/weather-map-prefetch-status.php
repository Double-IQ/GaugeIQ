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
 'completed_tiles' => max(0, (int)($progress['completed_tiles'] ?? 0)),
 'total_tiles' => max(0, (int)($progress['total_tiles'] ?? 0)),
 'downloaded_tiles' => max(0, (int)($progress['downloaded_tiles'] ?? 0)),
 'message' => substr((string)($state['message'] ?? ''), 0, 250)
], JSON_UNESCAPED_SLASHES);
