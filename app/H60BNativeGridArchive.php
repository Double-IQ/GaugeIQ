<?php
declare(strict_types=1);

/**
 * Fetches exact timestamped H60B native NetCDF-derived grids from the
 * published observation archive. No nearest-time substitution is permitted.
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

        $url = 'https://raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-data/observations/' . rawurlencode($filename);
        $download = false;
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_USERAGENT => 'GaugeIQ-H60B-Native-Archive/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if ($status === 200 && is_string($response)) {
                $download = $response;
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'timeout' => 45,
                    'follow_location' => 1,
                    'user_agent' => 'GaugeIQ-H60B-Native-Archive/1.0',
                ],
            ]);
            $download = @file_get_contents($url, false, $context);
        }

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
                $chunk = gzread($stream, 20 - strlen($header));
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $header .= $chunk;
            }
            if (strlen($header) !== 20 || substr($header, 0, 8) !== 'GIQH60B1') {
                return false;
            }
            $values = unpack('Ptimestamp/Vcount', substr($header, 8));
            return (int)($values['timestamp'] ?? 0) === $expectedTimestamp &&
                (int)($values['count'] ?? -1) >= 0;
        } finally {
            gzclose($stream);
        }
    }
}
