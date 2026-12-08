<?php
declare(strict_types=1);

// Same-origin cached proxy for NASA SDO's public 0193 Å solar image.
// NASA does not provide browser CORS headers, so fetch it server-side and
// serve the validated JPEG from GaugeIQ's own origin.
$source = 'https://sdo.gsfc.nasa.gov/assets/img/latest/latest_1024_0193.jpg';
$cacheDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'gaugeiq-cache';
$cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'nasa-sdo-0193-latest.jpg';
$maxAge = 6 * 60 * 60;

if (is_file($cacheFile) && filesize($cacheFile) > 10000 && filemtime($cacheFile) > time() - $maxAge) {
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=1800');
    header('X-Content-Type-Options: nosniff');
    readfile($cacheFile);
    exit;
}

if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
    http_response_code(503);
    exit('Solar image cache unavailable');
}

$data = false;
if (function_exists('curl_init')) {
    $ch = curl_init($source);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_USERAGENT => 'GaugeIQ/1.0 (NASA SDO solar image cache)',
    ]);
    $data = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($status < 200 || $status >= 300) $data = false;
} else {
    $context = stream_context_create(['http' => [
        'timeout' => 25,
        'follow_location' => 1,
        'user_agent' => 'GaugeIQ/1.0 (NASA SDO solar image cache)',
    ]]);
    $data = @file_get_contents($source, false, $context);
}

if (!is_string($data) || strlen($data) < 10000 || substr($data, 0, 2) !== "\xFF\xD8") {
    http_response_code(502);
    exit('NASA SDO solar image could not be retrieved');
}

$tempFile = $cacheFile . '.tmp';
if (@file_put_contents($tempFile, $data, LOCK_EX) !== false) {
    @rename($tempFile, $cacheFile);
}

header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=1800');
header('X-Content-Type-Options: nosniff');
echo $data;
