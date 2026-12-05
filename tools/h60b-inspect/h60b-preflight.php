<?php
declare(strict_types=1);

/**
 * CLI-only preflight for the standalone H60B numerical renderer.
 * This does not publish into GaugeIQ's production weather-map cache.
 *
 * Usage:
 * php h60b-preflight.php <file.nc|file.nc.gz> <expectedUTC> <west> <south> <east> <north> <minZoom> <maxZoom> <stagingDir> [binaryPath]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit($code);
}

if ($argc < 10 || $argc > 11) {
    fail('Usage: php h60b-preflight.php <file.nc|file.nc.gz> <expectedUTC> <west> <south> <east> <north> <minZoom> <maxZoom> <stagingDir> [binaryPath]', 2);
}

if (!function_exists('proc_open')) {
    fail('PHP proc_open is unavailable; this host cannot launch the standalone H60B renderer from PHP.');
}

[$script, $file, $expectedUtc, $west, $south, $east, $north, $minZoom, $maxZoom, $stagingDir] = array_slice($argv, 0, 10);
$binary = $argv[10] ?? (__DIR__ . DIRECTORY_SEPARATOR . 'h60b-inspect-linux-amd64');

if (!is_file($file) || !is_readable($file)) {
    fail('H60B input file is missing or unreadable.');
}
$file = realpath($file) ?: $file;
if (!is_file($binary) || !is_executable($binary)) {
    fail('Standalone H60B binary is missing or not executable: ' . $binary);
}
$binary = realpath($binary) ?: $binary;
if (!str_starts_with($stagingDir, DIRECTORY_SEPARATOR)) {
    $stagingDir = __DIR__ . DIRECTORY_SEPARATOR . $stagingDir;
}

try {
    $expected = new DateTimeImmutable($expectedUtc);
} catch (Throwable $error) {
    fail('Expected observation timestamp is invalid: ' . $error->getMessage(), 2);
}
if ($expected->getOffset() !== 0) {
    fail('Expected observation timestamp must be UTC (Z or +00:00).', 2);
}
$expectedUtc = $expected->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

$numbers = array_map('floatval', [$west, $south, $east, $north]);
if (!is_finite($numbers[0]) || !is_finite($numbers[1]) || !is_finite($numbers[2]) || !is_finite($numbers[3])) {
    fail('Geographic bounds must be finite numbers.', 2);
}
if (!ctype_digit($minZoom) || !ctype_digit($maxZoom)) {
    fail('Zoom levels must be whole numbers.', 2);
}

$command = [
    $binary,
    'render-bounds',
    $file,
    $west,
    $south,
    $east,
    $north,
    $minZoom,
    $maxZoom,
    $stagingDir,
    $expectedUtc,
];

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];

$process = proc_open($command, $descriptors, $pipes, __DIR__, null, ['bypass_shell' => true]);
if (!is_resource($process)) {
    fail('PHP could not start the standalone H60B renderer.');
}

fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]) ?: '';
$stderr = stream_get_contents($pipes[2]) ?: '';
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);

if ($exitCode !== 0) {
    fail('H60B renderer failed (exit ' . $exitCode . '): ' . trim($stderr ?: $stdout));
}

$manifestPath = rtrim($stagingDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'frame-manifest.json';
if (!is_file($manifestPath)) {
    fail('Renderer exited successfully but did not publish a tile-set manifest.');
}
$manifest = json_decode((string) file_get_contents($manifestPath), true);
if (!is_array($manifest) || ($manifest['tile_set_complete'] ?? false) !== true) {
    fail('H60B tile-set manifest is missing or incomplete.');
}
if (($manifest['observation_time_utc'] ?? null) !== $expectedUtc) {
    fail('Manifest timestamp does not match the requested cloud-frame timestamp.');
}
$tilePaths = $manifest['tile_paths'] ?? [];
if (!is_array($tilePaths) || count($tilePaths) < 1 || count($tilePaths) !== (int) ($manifest['tile_count'] ?? 0)) {
    fail('Manifest tile list is incomplete.');
}
foreach ($tilePaths as $relativePath) {
    if (!is_string($relativePath) || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
        fail('Manifest contains an unsafe tile path.');
    }
    $tilePath = rtrim($stagingDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_file($tilePath) || filesize($tilePath) === 0) {
        fail('A tile listed in the manifest is missing or empty: ' . $relativePath);
    }
}

echo json_encode([
    'ok' => true,
    'observation_time_utc' => $expectedUtc,
    'tile_count' => count($tilePaths),
    'manifest' => $manifestPath,
    'renderer_output' => trim($stderr),
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
