<?php
declare(strict_types=1);

/**
 * Resolves exact timestamped H60B grids acquired directly by the cPanel worker.
 * No remote archive fallback or nearest-time substitution is permitted.
 */
final class H60BNativeGridArchive
{
    public static function pathForObservation(string $time, string $cacheRoot): ?string
    {
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\\TH:i:s\\Z',
            $time,
            new DateTimeZone('UTC')
        );
        if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
            throw new InvalidArgumentException('H60B archive lookup requires an exact UTC observation timestamp.');
        }

        $filename = $date->format('Ymd\\THi\\Z') . '.h60b.gz';
        $directory = rtrim($cacheRoot, '/') . '/native/observations';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the native H60B observation cache.');
        }
        $path = $directory . '/' . $filename;
        if (self::matchesObservation($path, $date->getTimestamp())) {
            return $path;
        }

        // H60B acquisition and decoding happen directly on the cPanel host.
        // A missing exact-time observation remains unavailable; never fetch it remotely.
        return null;
    }

    /**
     * Validate a staged native archive against its exact UTC observation time.
     * This is used by the authenticated home-rain-server ingest endpoint before
     * an uploaded file can replace a published local observation.
     */
    public static function validateArchive(string $path, string $time): bool
    {
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\\TH:i:s\\Z',
            $time,
            new DateTimeZone('UTC')
        );
        if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
            throw new InvalidArgumentException('H60B archive validation requires an exact UTC observation timestamp.');
        }
        return self::matchesObservation($path, $date->getTimestamp());
    }

    /**
     * Keep the local exact-time grid cache bounded. The cPanel worker
     * retains the newest observations; this mirrors that rolling retention
     * without deleting any grid needed during the current prefetch run.
     */
    public static function pruneCache(string $cacheRoot, int $keep = 12, array $protectedObservationTimes = []): void
    {
        if ($keep < 4 || $keep > 64) {
            throw new InvalidArgumentException('Native H60B cache retention must be between 4 and 64 frames.');
        }
        $directory = rtrim($cacheRoot, '/') . '/native/observations';
        if (!is_dir($directory)) {
            return;
        }

        // Keep the native archives referenced by the newly published timeline
        // even when older than other cached observations. The ordinary rolling
        // limit applies only to unreferenced files.
        $protectedPaths = [];
        foreach ($protectedObservationTimes as $time) {
            if (!is_string($time)) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat(
                '!Y-m-d\\TH:i:s\\Z',
                $time,
                new DateTimeZone('UTC')
            );
            if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
                throw new InvalidArgumentException('Protected H60B cache timestamps must be exact UTC observation times.');
            }
            $path = $directory . '/' . $date->format('Ymd\\THi\\Z') . '.h60b.gz';
            if (is_file($path)) {
                $protectedPaths[$path] = true;
            }
        }

        $files = glob($directory . '/*.h60b.gz') ?: [];
        $unprotectedFiles = array_values(array_filter(
            $files,
            static fn(string $path): bool => !isset($protectedPaths[$path])
        ));
        sort($unprotectedFiles, SORT_STRING);
        $remainingSlots = max(0, $keep - count($protectedPaths));
        $removeCount = max(0, count($unprotectedFiles) - $remainingSlots);
        for ($index = 0; $index < $removeCount; $index++) {
            @unlink($unprotectedFiles[$index]);
        }
    }

    private static function matchesObservation(string $path, int $expectedTimestamp): bool
    {
        if (!is_file($path) || (int)(filesize($path) ?: 0) <= 20) {
            return false;
        }
        $stream = @gzopen($path, 'rb');
        if ($stream === false) {
            return false;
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
                return false;
            }
            $values = unpack('Ptimestamp/Vcount', substr($header, 8));
            $timestamp = (int)($values['timestamp'] ?? 0);
            $count = (int)($values['count'] ?? -1);
            if ($timestamp !== $expectedTimestamp || $count < 0 || $count > 20000000) {
                return false;
            }

            // Validate every record, not just the header. Reading through EOF
            // also makes zlib verify the gzip trailer/CRC before this archive
            // can be treated as a usable local observation.
            $remaining = $count * 16;
            while ($remaining > 0) {
                $chunk = @gzread($stream, min(65536, $remaining));
                if (!is_string($chunk) || $chunk === '') {
                    return false;
                }
                $remaining -= strlen($chunk);
            }
            $extra = @gzread($stream, 1);
            return $extra === '' && gzeof($stream);
        } finally {
            gzclose($stream);
        }
    }
}
