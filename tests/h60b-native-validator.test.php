<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$validator = $root . '/tools/h60b-inspect/validate_native_grid.php';
$temp = sys_get_temp_dir() . '/gaugeiq-h60b-validator-' . bin2hex(random_bytes(5));
mkdir($temp, 0700, true);
$sourceName = 'H60B_20261222_1200_fixture.nc.gz';
$epoch = (new DateTimeImmutable('2026-12-22T12:00:00Z'))->getTimestamp();

function writeGrid(string $path, int $timestamp, int $count, int $payloadBytes): void
{
    $stream = gzopen($path, 'wb6');
    if ($stream === false) {
        throw new RuntimeException('Could not create H60B gzip fixture.');
    }
    gzwrite($stream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', $count) . str_repeat("\0", $payloadBytes));
    gzclose($stream);
}

function runValidator(string $validator, string $archive, string $sourceName): int
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($validator) . ' ' .
        escapeshellarg($archive) . ' ' . escapeshellarg($sourceName) . ' 2>&1';
    exec($command, $output, $status);
    return $status;
}

try {
    $valid = $temp . '/valid.h60b.gz';
    writeGrid($valid, $epoch, 1, 16);
    if (runValidator($validator, $valid, $sourceName) !== 0) {
        throw new RuntimeException('Valid H60B native archive was rejected.');
    }

    $wrongTime = $temp . '/wrong-time.h60b.gz';
    writeGrid($wrongTime, $epoch + 60, 1, 16);
    if (runValidator($validator, $wrongTime, $sourceName) === 0) {
        throw new RuntimeException('H60B archive timestamp mismatch was accepted.');
    }

    $truncated = $temp . '/truncated.h60b.gz';
    writeGrid($truncated, $epoch, 1, 8);
    if (runValidator($validator, $truncated, $sourceName) === 0) {
        throw new RuntimeException('Truncated H60B record payload was accepted.');
    }

    $corrupt = $temp . '/corrupt.h60b.gz';
    copy($valid, $corrupt);
    $bytes = file_get_contents($corrupt);
    $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 0x01);
    file_put_contents($corrupt, $bytes);
    if (runValidator($validator, $corrupt, $sourceName) === 0) {
        throw new RuntimeException('H60B gzip CRC corruption was accepted.');
    }

    echo "PASS: H60B timestamp, record count, truncated payload and gzip CRC validation.\n";
} finally {
    foreach (glob($temp . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($temp);
}
