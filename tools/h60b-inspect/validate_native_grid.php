<?php
declare(strict_types=1);

/**
 * Validate a GIQH60B1 gzip archive against its source observation timestamp.
 * inflate_add(..., ZLIB_FINISH) verifies the gzip trailer/CRC, including truncated trailers.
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

$input = @fopen($archive, 'rb');
if ($input === false) {
    fwrite(STDERR, "H60B archive cannot be opened.\n");
    exit(3);
}
$decoded = tmpfile();
if ($decoded === false) {
    fclose($input);
    fwrite(STDERR, "Could not create temporary H60B validation stream.\n");
    exit(3);
}
try {
    $inflater = inflate_init(ZLIB_ENCODING_GZIP);
    if ($inflater === false) {
        throw new RuntimeException('Could not initialise gzip validation.');
    }
    while (!feof($input)) {
        $compressed = fread($input, 65536);
        if ($compressed === false) {
            throw new RuntimeException('Could not read H60B gzip archive.');
        }
        if ($compressed === '' && feof($input)) {
            break;
        }
        $flush = feof($input) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH;
        $plain = @inflate_add($inflater, $compressed, $flush);
        if ($plain === false) {
            throw new RuntimeException('H60B gzip stream is corrupt, truncated or has an invalid CRC.');
        }
        $length = strlen($plain);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($decoded, substr($plain, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not stage decompressed H60B payload.');
            }
            $offset += $written;
        }
    }
    if (!feof($input)) {
        throw new RuntimeException('H60B gzip stream did not reach EOF.');
    }
    if (inflate_get_status($inflater) !== ZLIB_STREAM_END ||
        inflate_get_read_len($inflater) !== (int)filesize($archive)) {
        throw new RuntimeException('H60B gzip stream is incomplete or contains trailing data.');
    }
    rewind($decoded);
    $header = fread($decoded, 20);
    if (!is_string($header) || strlen($header) !== 20 || substr($header, 0, 8) !== 'GIQH60B1') {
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
        $chunk = fread($decoded, min(65536, $remaining));
        if (!is_string($chunk) || $chunk === '') {
            throw new RuntimeException('H60B archive record payload is truncated.');
        }
        $remaining -= strlen($chunk);
    }
    $extra = fread($decoded, 1);
    if ($extra !== '' || !feof($decoded)) {
        throw new RuntimeException('H60B archive contains trailing or unread payload bytes.');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(4);
} finally {
    fclose($input);
    fclose($decoded);
}
printf("PASS: H60B archive timestamp and %d record(s) verified.\n", $count);
