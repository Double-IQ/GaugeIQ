<?php
declare(strict_types=1);

/*
 * Public, read-only H-SAF FTP connectivity probe.
 * Runs the production worker's own credential loading and FTP directory
 * discovery, but stops before downloading or decoding any products.
 * Output contains no credentials or environment values.
 */
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");

function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$root = dirname(__DIR__);
$worker = $root . '/cron/refresh-h60b-native-local.sh';
$lockDir = $root . '/storage/locks';
if (!is_dir($lockDir) && !@mkdir($lockDir, 0750, true) && !is_dir($lockDir)) {
    http_response_code(500);
    exit('GaugeIQ storage is unavailable.');
}
$lock = @fopen($lockDir . '/hsaf-ftp-diagnostic.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    http_response_code(429);
    exit('An H-SAF FTP diagnostic is already running. Refresh shortly.');
}

$cacheFile = $lockDir . '/hsaf-ftp-diagnostic-result.json';
$cached = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : null;
if (is_array($cached) && (int)($cached['time'] ?? 0) > time() - 60) {
    $output = (string)($cached['output'] ?? 'No diagnostic output was recorded.');
    $exitCode = (int)($cached['exit'] ?? 1);
    $when = (string)($cached['when'] ?? '');
    $cachedResult = true;
} else {
    $output = '';
    $exitCode = 1;
    $when = gmdate('Y-m-d H:i:s') . ' UTC';
    $cachedResult = false;

    if (!is_file($worker) || !is_executable('/bin/bash')) {
        $output = 'The H-SAF worker or /bin/bash is unavailable.';
    } elseif (!function_exists('proc_open')) {
        $output = 'PHP proc_open is disabled; the FTP probe cannot be started from this page.';
    } else {
        @set_time_limit(150);
        putenv('GAUGEIQ_H60B_DIAGNOSTIC_ONLY=1');
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(['/bin/bash', $worker], $spec, $pipes, $root, null, ['bypass_shell' => true]);
        if (is_resource($process)) {
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 140);
            stream_set_timeout($pipes[2], 140);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $output = trim((string)$stdout . "\n" . (string)$stderr);
            if ($output === '') $output = 'The FTP worker returned no diagnostic output.';
        } else {
            $output = 'PHP could not start the H-SAF diagnostic worker.';
        }
        putenv('GAUGEIQ_H60B_DIAGNOSTIC_ONLY');
    }
    @file_put_contents($cacheFile, json_encode([
        'time' => time(),
        'when' => $when,
        'exit' => $exitCode,
        'output' => $output,
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);
}

flock($lock, LOCK_UN);
fclose($lock);
$success = $exitCode === 0 && str_contains($output, 'H-SAF FTP TEST: SUCCESS');
http_response_code($success ? 200 : 503);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>GaugeIQ · H-SAF FTP Test</title>
<style>
:root{color-scheme:dark;background:#07131d;color:#e5eef5;font:14px/1.55 system-ui,-apple-system,sans-serif}
*{box-sizing:border-box}body{margin:0;padding:24px 16px}main{max-width:850px;margin:auto}
small{color:#8eabba;font-weight:700;letter-spacing:.16em}h1{font-size:27px;margin:8px 0 18px}
section{border:1px solid #294052;border-radius:13px;background:#0d1d2a;padding:18px}
.result{font-size:16px;font-weight:800;color:<?= $success ? "#45d6a0" : "#ff9b9b" ?>}
pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#040b12;border-radius:9px;padding:14px;color:#d8e7f4;font:12px/1.6 ui-monospace,monospace}
p{color:#a9bac8}.meta{font-size:11px;color:#8eabba}
</style>
</head>
<body><main>
<small>GAUGEIQ · LIVE SERVER TEST</small>
<h1>H-SAF FTP connectivity</h1>
<section>
<div class="result"><?= $success ? 'CONNECTION SUCCESSFUL' : 'CONNECTION FAILED' ?></div>
<p><?= $cachedResult ? 'Recent result (60-second cache)' : 'Fresh test executed by the GaugeIQ server' ?> · <?= e($when) ?></p>
<pre><?= e($output) ?></pre>
<p class="meta">Uses GaugeIQ’s configured H-SAF account. Credentials are never displayed. Tests authenticated FTP access and H60B directory listing only; it does not download product files.</p>
</section>
</main></body></html>
