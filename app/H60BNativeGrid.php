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


    /**
     * Render exact native NetCDF rainfall values into prepared Web Mercator PNG tiles.
     * No WMS colours or interpolation are used. Only finite rr >= 0.2 mm/h
     * with a valid non-negative qind value can paint a pixel.
     *
     * @param array<int, array{z:int,x:int,y:int}> $tiles
     * @return array<string, string> PNG bytes keyed by "z/x/y"
     */
    public static function renderTiles(
        string $gzipPath,
        array $tiles,
        int $zoom = 2,
        int $size = 1024
    ): array {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng') ||
            !function_exists('imagesetpixel') || !function_exists('imagecolorat')) {
            throw new RuntimeException('PHP GD is required to render native H60B map tiles.');
        }
        if (!is_file($gzipPath) || !is_readable($gzipPath)) {
            throw new RuntimeException('Native H60B grid is unavailable for map rendering.');
        }
        if ($zoom < 0 || $zoom > 20 || $size < 64 || $size > 2048) {
            throw new InvalidArgumentException('Native H60B tile dimensions are unsupported.');
        }

        $tileCount = 1 << $zoom;
        $images = [];
        $colours = [
            'light' => [0, 229, 255],
            'moderate' => [166, 255, 0],
            'heavy' => [255, 140, 0],
            'very_heavy' => [255, 208, 0],
            'extreme' => [255, 48, 48],
        ];
        $colourRanks = [];
        foreach ($colours as $rank => $rgb) {
            $colourRanks[($rgb[0] << 16) | ($rgb[1] << 8) | $rgb[2]] = match ($rank) {
                'light' => 1, 'moderate' => 2, 'heavy' => 3,
                'very_heavy' => 4, 'extreme' => 5,
            };
        }

        foreach ($tiles as $tile) {
            $z = (int)($tile['z'] ?? -1);
            $x = (int)($tile['x'] ?? -1);
            $y = (int)($tile['y'] ?? -1);
            if ($z !== $zoom || $x < 0 || $x >= $tileCount || $y < 0 || $y >= $tileCount) {
                throw new InvalidArgumentException('Native H60B tile coordinates are invalid.');
            }
            $key = $z . '/' . $x . '/' . $y;
            if (isset($images[$key])) continue;
            $image = imagecreatetruecolor($size, $size);
            if ($image === false) throw new RuntimeException('Could not allocate a native H60B map tile.');
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            $images[$key] = $image;
        }

        $stream = @gzopen($gzipPath, 'rb');
        if ($stream === false) {
            foreach ($images as $image) imagedestroy($image);
            throw new RuntimeException('Could not open the native H60B grid for map rendering.');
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

            $worldPixels = $tileCount * $size;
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
                        !is_finite($quality) || $rate < 0.2 || $quality < 0.0 ||
                        $lat < -85.05112878 || $lat > 85.05112878 ||
                        $lon < -180.0 || $lon > 180.0) {
                        continue;
                    }

                    $sinLatitude = sin(deg2rad($lat));
                    $globalX = (($lon + 180.0) / 360.0) * $worldPixels;
                    $globalY = (0.5 - log((1.0 + $sinLatitude) / (1.0 - $sinLatitude)) /
                        (4.0 * M_PI)) * $worldPixels;
                    if (!is_finite($globalX) || !is_finite($globalY) ||
                        $globalX < 0.0 || $globalX >= $worldPixels ||
                        $globalY < 0.0 || $globalY >= $worldPixels) {
                        continue;
                    }
                    $tileX = (int)floor($globalX / $size);
                    $tileY = (int)floor($globalY / $size);
                    $key = $zoom . '/' . $tileX . '/' . $tileY;
                    if (!isset($images[$key])) continue;
                    $pixelX = max(0, min($size - 1, (int)floor($globalX - $tileX * $size)));
                    $pixelY = max(0, min($size - 1, (int)floor($globalY - $tileY * $size)));

                    $intensity = match (true) {
                        $rate <= 1.0 => 'light',
                        $rate <= 2.0 => 'moderate',
                        $rate <= 5.0 => 'heavy',
                        $rate <= 10.0 => 'very_heavy',
                        default => 'extreme',
                    };
                    $rgb = $colours[$intensity];
                    $packed = ($rgb[0] << 16) | ($rgb[1] << 8) | $rgb[2];
                    $existing = imagecolorat($images[$key], $pixelX, $pixelY);
                    $existingRgb = $existing & 0xFFFFFF;
                    if (($colourRanks[$existingRgb] ?? 0) >= $colourRanks[$packed]) continue;
                    $colour = imagecolorallocatealpha($images[$key], $rgb[0], $rgb[1], $rgb[2], 0);
                    imagesetpixel($images[$key], $pixelX, $pixelY, $colour);
                }
                $processed += $batchCount;
            }

            $pngs = [];
            foreach ($images as $key => $image) {
                ob_start();
                imagepng($image);
                $png = ob_get_clean();
                if (!is_string($png) || substr($png, 0, 8) !== "\\x89PNG\\r\\n\\x1a\\n") {
                    throw new RuntimeException('Native H60B map tile encoding failed.');
                }
                $pngs[$key] = $png;
                imagedestroy($image);
            }
            return $pngs;
        } catch (Throwable $error) {
            foreach ($images as $image) {
                if ($image instanceof GdImage) @imagedestroy($image);
            }
            throw $error;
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
