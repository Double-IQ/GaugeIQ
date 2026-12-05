<?php
declare(strict_types=1);

/**
 * CLI-only H-SAF FTP + numerical renderer preflight.
 * Downloads one official H60B file and writes test tiles to a temporary directory.
 * It never publishes to GaugeIQ's production weather-map cache.
 *
 * Usage: php h60b-ftp-preflight.php YYYYMMDD_HHMM
 * Example: php h60b-ftp-preflight.php 20261205_0000
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function h60bFail(string $message, int $code = 1): never
{
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit($code);
}

if ($argc !== 2 || !preg_match('/^\d{8}_\d{4}$/', $argv[1])) {
    h60bFail('Usage: php h60b-ftp-preflight.php YYYYMMDD_HHMM', 2);
}
if (!extension_loaded('curl')) {
    h60bFail('PHP cURL extension is unavailable on this host.');
}
if (!function_exists('proc_open')) {
    h60bFail('PHP proc_open is unavailable; this host cannot launch the standalone H60B renderer.');
}

$stamp = $argv[1];
$observation = DateTimeImmutable::createFromFormat('!Ymd_Hi', $stamp, new DateTimeZone('UTC'));
$parseErrors = DateTimeImmutable::getLastErrors();
if (!$observation || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))) {
    h60bFail('Observation timestamp is not a valid UTC YYYYMMDD_HHMM value.', 2);
}
$expectedUtc = $observation->format('Y-m-d\TH:i:s\Z');
$filename = 'h60_' . $stamp . '_fdk.nc.gz';

$projectRoot = dirname(__DIR__, 2);
$credentialsPath = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'h60b-credentials.php';
if (!is_file($credentialsPath)) {
    h60bFail('H-SAF credentials are not configured. Copy config/h60b-credentials.example.php to config/h60b-credentials.php and enter your account details.');
}
$credentials = require $credentialsPath;
$username = is_array($credentials) ? trim((string) ($credentials['username'] ?? '')) : '';
$password = is_array($credentials) ? (string) ($credentials['password'] ?? '') : '';
if ($username === '' || $password === '') {
    h60bFail('H-SAF username/password are empty in config/h60b-credentials.php.');
}

$workDir = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'h60b-test'
    . DIRECTORY_SEPARATOR . $stamp . '-' . bin2hex(random_bytes(4));
if (!mkdir($workDir, 0700, true) && !is_dir($workDir)) {
    h60bFail('Could not create temporary H60B preflight directory.');
}
$downloadPath = $workDir . DIRECTORY_SEPARATOR . $filename;
$handle = fopen($downloadPath, 'wb');
if ($handle === false) {
    h60bFail('Could not create temporary H60B download file.');
}

$url = 'ftp://ftphsaf.meteoam.it/products/h60/h60_cur_mon_data/' . $filename;
$curl = curl_init($url);
if ($curl === false) {
    fclose($handle);
    h60bFail('Could not initialize the FTP download.');
}
curl_setopt_array($curl, [
    CURLOPT_USERPWD => $username . ':' . $password,
    CURLOPT_FTP_USE_EPSV => true,
    CURLOPT_FTP_SKIP_PASV_IP => true,
    CURLOPT_CONNECTTIMEOUT => 30,
    CURLOPT_TIMEOUT => 600,
    CURLOPT_FAILONERROR => true,
    CURLOPT_FILE => $handle,
    CURLOPT_FOLLOWLOCATION => false,
]);
$downloaded = curl_exec($curl);
$curlError = curl_error($curl);
$responseCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);
fclose($handle);

if ($downloaded === false) {
    @unlink($downloadPath);
    h60bFail('H-SAF FTP download failed (response ' . $responseCode . '): ' . $curlError);
}
$size = filesize($downloadPath);
$magic = file_get_contents($downloadPath, false, null, 0, 2);
if ($size === false || $size < 1024 || $magic !== "\x1f\x8b") {
    @unlink($downloadPath);
    h60bFail('Downloaded H60B file is empty, too small, or not a gzip file.');
}

$binary = __DIR__ . DIRECTORY_SEPARATOR . 'h60b-inspect-linux-amd64';
$preflight = __DIR__ . DIRECTORY_SEPARATOR . 'h60b-preflight.php';
if (!is_file($binary) || !is_executable($binary)) {
    h60bFail('Static renderer is missing or not executable: ' . $binary . '. Upload the Linux x86-64 Actions artifact beside this script and set executable permissions.');
}
if (!is_file($preflight)) {
    h60bFail('h60b-preflight.php is missing beside the FTP preflight script.');
}

$stagingDir = $workDir . DIRECTORY_SEPARATOR . 'tiles';
$command = [
    PHP_BINARY,
    $preflight,
    $downloadPath,
    $expectedUtc,
    '11.8682',
    '-41.9701',
    '43.9968',
    '-24.0038',
    '2',
    '4',
    $stagingDir,
    $binary,
];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$process = proc_open($command, $descriptors, $pipes, __DIR__, null, ['bypass_shell' => true]);
if (!is_resource($process)) {
    h60bFail('Could not start the PHP H60B preflight runner.');
}
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]) ?: '';
$stderr = stream_get_contents($pipes[2]) ?: '';
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);
if ($exitCode !== 0) {
    h60bFail('Downloaded file failed numerical preflight: ' . trim($stderr ?: $stdout));
}
$result = json_decode($stdout, true);
if (!is_array($result) || ($result['ok'] ?? false) !== true) {
    h60bFail('PHP preflight returned an invalid result: ' . trim($stdout));
}

echo json_encode([
    'ok' => true,
    'source_file' => $filename,
    'download_bytes' => $size,
    'observation_time_utc' => $expectedUtc,
    'tile_count' => $result['tile_count'],
    'manifest' => $result['manifest'],
    'work_directory' => $workDir,
    'production_cache_modified' => false,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
