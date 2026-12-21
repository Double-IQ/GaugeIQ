<?php
declare(strict_types=1);

/**
 * Fetches exact timestamped H60B native NetCDF-derived grids from the
 * published observation archive. No nearest-time substitution is permitted.
 */
final class H60BNativeGridArchive
{
    public static function pathForObservation(string $time, string $cacheRoot, string $token = '', bool $localOnly = false): ?string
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

        // Once local-only mode is enabled, a missing exact-time grid is unavailable;
        // never silently reintroduce a GitHub runtime dependency.
        if ($localOnly) {
            return null;
        }

        require_once __DIR__ . '/GitHubH60BDataDownloader.php';
        $download = GitHubH60BDataDownloader::download('observations/' . $filename, $token);

        if (!is_string($download) || strlen($download) <= 20 ||
            substr($download, 0, 2) !== "\x1f\x8b") {
            return null;
        }

        $temporary = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($temporary, $download, LOCK_EX) !== strlen($download) ||
            !@rename($temporary, $path)) {
            @unlink($temporary);
            return null;
        }

        return self::matchesObservation($path, $date->getTimestamp()) ? $path : null;
    }

    /**
     * Keep the local exact-time grid cache bounded. The publisher archive
     * retains the newest observations; this mirrors that rolling retention
     * without deleting any grid needed during the current prefetch run.
     */
    public static function pruneCache(string $cacheRoot, int $keep = 12): void
    {
        if ($keep < 4 || $keep > 64) {
            throw new InvalidArgumentException('Native H60B cache retention must be between 4 and 64 frames.');
        }
        $directory = rtrim($cacheRoot, '/') . '/native/observations';
        if (!is_dir($directory)) {
            return;
        }
        $files = glob($directory . '/*.h60b.gz') ?: [];
        sort($files, SORT_STRING);
        $removeCount = max(0, count($files) - $keep);
        for ($index = 0; $index < $removeCount; $index++) {
            @unlink($files[$index]);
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
