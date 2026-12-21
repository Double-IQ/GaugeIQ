<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BNativeGridArchive.php';

function h60bArchiveAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/gaugeiq-h60b-local-only-' . bin2hex(random_bytes(5));
if (!mkdir($root, 0750, true) && !is_dir($root)) {
    throw new RuntimeException('Could not create temporary H60B archive test directory.');
}

try {
    $time = '2026-12-21T10:30:00Z';
    $timestamp = (new DateTimeImmutable($time))->getTimestamp();

    // Missing local data in local-only mode must return unavailable without
    // trying the GitHub downloader.
    $missing = H60BNativeGridArchive::pathForObservation($time, $root, '', true);
    h60bArchiveAssert($missing === null, 'Missing local-only observation should return null.');

    $directory = $root . '/native/observations';
    $filename = gmdate('Ymd\\THi\\Z', $timestamp) . '.h60b.gz';
    $path = $directory . '/' . $filename;
    $stream = gzopen($path, 'wb9');
    if ($stream === false) {
        throw new RuntimeException('Could not create local H60B archive fixture.');
    }
    gzwrite($stream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', 0));
    gzclose($stream);

    $resolved = H60BNativeGridArchive::pathForObservation($time, $root, '', true);
    h60bArchiveAssert($resolved === $path, 'Valid local observation should resolve in local-only mode.');

    // A valid-looking header with a missing record payload must be rejected.
    $stream = gzopen($path, 'wb9');
    if ($stream === false) {
        throw new RuntimeException('Could not create truncated H60B archive fixture.');
    }
    gzwrite($stream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', 1));
    gzclose($stream);
    $truncated = H60BNativeGridArchive::pathForObservation($time, $root, '', true);
    h60bArchiveAssert($truncated === null, 'Archive with a truncated record payload should return null.');

    // Even a complete record payload is invalid when the gzip checksum fails.
    $stream = gzopen($path, 'wb9');
    if ($stream === false) {
        throw new RuntimeException('Could not create H60B checksum fixture.');
    }
    gzwrite($stream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', 1) . str_repeat("\\0", 16));
    gzclose($stream);
    $compressed = file_get_contents($path);
    if (!is_string($compressed) || strlen($compressed) < 8) {
        throw new RuntimeException('Could not read H60B checksum fixture.');
    }
    $checksumOffset = strlen($compressed) - 8;
    $compressed[$checksumOffset] = chr(ord($compressed[$checksumOffset]) ^ 0xFF);
    file_put_contents($path, $compressed);
    $badChecksum = H60BNativeGridArchive::pathForObservation($time, $root, '', true);
    h60bArchiveAssert($badChecksum === null, 'Archive with an invalid gzip checksum should return null.');

    // Corrupt local content must never be treated as a valid exact-time grid.
    file_put_contents($path, 'not-a-gzip-grid');
    $corrupt = H60BNativeGridArchive::pathForObservation($time, $root, '', true);
    h60bArchiveAssert($corrupt === null, 'Corrupt local-only observation should return null.');

    echo "PASS: H60B local-only lookup accepts valid local grids and never falls back for missing/corrupt grids.\n";
} finally {
    foreach (glob($root . '/native/observations/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($root . '/native/observations');
    @rmdir($root . '/native');
    @rmdir($root);
}
