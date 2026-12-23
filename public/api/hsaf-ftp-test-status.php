<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
$root = dirname(__DIR__, 2);
$statePath = $root . '/storage/locks/hsaf-ftp-diagnostic-state.json';
$logPath = $root . '/storage/logs/hsaf-ftp-diagnostic.log';
$state = is_file($statePath) ? json_decode((string)@file_get_contents($statePath), true) : null;
if (!is_array($state)) $state = ['status' => 'idle', 'exit_code' => null, 'started_at' => '', 'finished_at' => ''];
$log = is_file($logPath) ? (string)@file_get_contents($logPath) : '';
if (strlen($log) > 12000) $log = substr($log, -12000);
echo json_encode([
 'status' => in_array(($state['status'] ?? ''), ['idle','running','success','failed'], true) ? $state['status'] : 'unknown',
 'exit_code' => isset($state['exit_code']) ? (int)$state['exit_code'] : null,
 'started_at' => substr((string)($state['started_at'] ?? ''), 0, 32),
 'finished_at' => substr((string)($state['finished_at'] ?? ''), 0, 32),
 'output' => $log
], JSON_UNESCAPED_SLASHES);
