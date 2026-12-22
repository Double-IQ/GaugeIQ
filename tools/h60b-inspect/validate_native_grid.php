<?php
declare(strict_types=1);

/**
 * Validate a GIQH60B1 gzip archive against the source observation timestamp.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php validate_native_grid.php ARCHIVE SOURCE_FILENAME\n");
    exit(2);
}
$archive = $argv[1];
$sourceName = basename($argv[2]);
if (!is_file($archive) || (int)(filesize($archive) ?: 0) <= 20) {
    fwrite(STDERR, "H60B native archive is missing or too small.\n");
    exit(2);
}
if (preg_match('/_(\d{8})_(\d{4})_/', $sourceName, $match) !== 1) {
    fwrite(STDERR, "H60B source filename does not contain its UTC observation timestamp.\n");
    exit(2);
}
$observation = DateTimeImmutable::createFromFormat(
    '!YmdHi',
    $match[1] . $match[2],
    new DateTimeZone('UTC')
);
if (!$observation || $observation->format('YmdHi') !== $match[1] . $match[2]) {
    fwrite(STDERR, "H60B source observation timestamp is invalid.\n");
    exit(2);
}
$stream = @gzopen($archive, 'rb');
if ($stream === false) {
    fwrite(STDERR, "H60B archive is not a readable gzip stream.\n");
    exit(3);
}
try {
    $header = '';
    while (strlen($header) < 20 && !gzeof($stream)) {
        $chunk = @gzread($stream, 20 - strlen($header));
        if (!is_string($chunk) || $chunk === '') {
            break;
        }
        $header .= $chunk;
    }
    if (strlen($header) !== 20 || substr($header, 0, 8) !== 'GIQH60B1') {
        throw new RuntimeException('H60B archive header is invalid.');
    }
    $values = unpack('Ptimestamp/Vcount', substr($header, 8));
    $timestamp = (int)($values['timestamp'] ?? 0);
    $count = (int)($values['count'] ?? -1);
    if ($timestamp !== $observation->getTimestamp() || $count < 0 || $count > 20000000) {
        throw new RuntimeException('H60B archive timestamp or record count is invalid.');
    }
    $remaining = $count * 16;
    while ($remaining > 0) {
        $chunk = @gzread($stream, min(65536, $remaining));
        if (!is_string($chunk) || $chunk === '') {
            throw new RuntimeException('H60B archive record payload is truncated.');
        }
        $remaining -= strlen($chunk);
    }
    $extra = @gzread($stream, 1);
    if ($extra !== '' || !gzeof($stream)) {
        throw new RuntimeException('H60B archive contains trailing or unread payload bytes.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(4);
} finally {
    gzclose($stream);
}
printf("PASS: H60B archive timestamp and %d record(s) verified.\n", $count);
