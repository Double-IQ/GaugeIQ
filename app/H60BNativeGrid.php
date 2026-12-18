<?php
declare(strict_types=1);

require_once __DIR__ . '/H60BRainIntelligence.php';

/**
 * Streams the compact native H60B grid published by the H-SAF inspection
 * workflow and finds the nearest measurable native rr pixel for each location.
 *
 * Binary format: 8-byte magic, uint64 little-endian UTC epoch, uint32 record
 * count, then float32 little-endian latitude, longitude, rr (mm/h), qind (%).
 */
final class H60BNativeGrid
{
    private const MAGIC = 'GIQH60B1';
    private const RECORD_BYTES = 16;

    public static function nearestWetPixels(
        string $gzipPath,
        array $locations,
        float $maximumDistanceKm = 50.0
    ): array {
        if (!is_file($gzipPath) || !is_readable($gzipPath)) {
            throw new RuntimeException('Native H60B grid is unavailable.');
        }
        if (!is_finite($maximumDistanceKm) || $maximumDistanceKm <= 0.0) {
            throw new InvalidArgumentException('Maximum H60B search distance must be positive.');
        }
        foreach ($locations as $id => $point) {
            if (!is_array($point) || !is_numeric($point['latitude'] ?? null) ||
                !is_numeric($point['longitude'] ?? null)) {
                throw new InvalidArgumentException('Every H60B location requires latitude and longitude.');
            }
            H60BRainIntelligence::distanceKm(
                (float)$point['latitude'], (float)$point['longitude'],
                (float)$point['latitude'], (float)$point['longitude']
            );
        }

        $stream = @gzopen($gzipPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Could not open the native H60B grid.');
        }
        try {
            $header = self::readExact($stream, 20);
            if (substr($header, 0, 8) !== self::MAGIC) {
                throw new RuntimeException('Native H60B grid header is invalid.');
            }
            $headerValues = unpack('Ptimestamp/Vcount', substr($header, 8));
            $timestamp = (int)($headerValues['timestamp'] ?? 0);
            $count = (int)($headerValues['count'] ?? -1);
            if ($timestamp <= 0 || $count < 0 || $count > 20000000) {
                throw new RuntimeException('Native H60B grid header values are invalid.');
            }

            $results = [];
            $bounds = [];
            foreach ($locations as $id => $point) {
                $lat = (float)$point['latitude'];
                $lon = (float)$point['longitude'];
                $cos = max(0.1, abs(cos(deg2rad($lat))));
                $bounds[$id] = [
                    'lat_min' => $lat - $maximumDistanceKm / 110.5,
                    'lat_max' => $lat + $maximumDistanceKm / 110.5,
                    'lon_min' => $lon - $maximumDistanceKm / (110.5 * $cos),
                    'lon_max' => $lon + $maximumDistanceKm / (110.5 * $cos),
                ];
                $results[$id] = [
                    'nearest_wet_pixel' => null,
                    'wet_pixels_within_radius' => 0,
                    'radar_pixels' => [],
                    'coverage_radius_km' => $maximumDistanceKm,
                ];
            }

            $processed = 0;
            while ($processed < $count) {
                $batchCount = min(4096, $count - $processed);
                $chunk = self::readExact($stream, $batchCount * self::RECORD_BYTES);
                $values = unpack('g*', $chunk);
                for ($offset = 1; $offset <= $batchCount * 4; $offset += 4) {
                    $lat = (float)$values[$offset];
                    $lon = (float)$values[$offset + 1];
                    $rate = (float)$values[$offset + 2];
                    $quality = (float)$values[$offset + 3];
                    if (!is_finite($lat) || !is_finite($lon) || !is_finite($rate) ||
                        !is_finite($quality) || $quality < 0.0 || $rate < 0.2) {
                        continue;
                    }
                    foreach ($locations as $id => $point) {
                        $box = $bounds[$id];
                        if ($lat < $box['lat_min'] || $lat > $box['lat_max'] ||
                            $lon < $box['lon_min'] || $lon > $box['lon_max']) {
                            continue;
                        }
                        $distance = H60BRainIntelligence::distanceKm(
                            (float)$point['latitude'], (float)$point['longitude'], $lat, $lon
                        );
                        if ($distance > $maximumDistanceKm) {
                            continue;
                        }
                        $results[$id]['wet_pixels_within_radius']++;
                        // Preserve the complete local native precipitation field for the
                        // Rain Radar. The nearest-pixel summary alone is not a radar image.
                        if ($distance <= 50.0 && count($results[$id]['radar_pixels']) < 5000) {
                            $intensity = match (true) {
                                $rate <= 1.0 => 'light',
                                $rate <= 2.0 => 'moderate',
                                $rate <= 5.0 => 'heavy',
                                $rate <= 10.0 => 'very_heavy',
                                default => 'extreme',
                            };
                            $results[$id]['radar_pixels'][] = [
                                'latitude' => round($lat, 5),
                                'longitude' => round($lon, 5),
                                'rainfall_mm_per_hour' => round($rate, 2),
                                'quality_index_percent' => round($quality, 1),
                                'distance_km' => round($distance, 2),
                                'intensity' => $intensity,
                            ];
                        }
                        $current = $results[$id]['nearest_wet_pixel'];
                        if ($current === null || $distance < $current['distance_km']) {
                            $results[$id]['nearest_wet_pixel'] = [
                                'latitude' => round($lat, 5),
                                'longitude' => round($lon, 5),
                                'rainfall_mm_per_hour' => round($rate, 2),
                                'quality_index_percent' => $quality >= 0.0 ? round($quality, 1) : null,
                                'distance_km' => round($distance, 2),
                            ];
                        }
                    }
                }
                $processed += $batchCount;
            }

            foreach ($results as &$result) {
                $result['observation_time'] = gmdate('c', $timestamp);
                $result['wet_pixel_count_global'] = $count;
            }
            unset($result);
            return $results;
        } finally {
            gzclose($stream);
        }
    }

    private static function readExact($stream, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && !gzeof($stream)) {
            $chunk = gzread($stream, $length - strlen($data));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if (strlen($data) !== $length) {
            throw new RuntimeException('Native H60B grid is truncated or corrupt.');
        }
        return $data;
    }
}
