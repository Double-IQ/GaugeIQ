<?php
declare(strict_types=1);

/**
 * Shared H60B image-analysis primitives.
 *
 * The production EUMETSAT prefetcher stores the original H60B WMS PNG beside
 * each styled tile as ".raw-source.png". These helpers classify that original
 * source palette and geolocate pixels without reading or changing the
 * presentation PNG. The output is categorical; it is not presented as a
 * native NetCDF measurement.
 */
final class H60BRainIntelligence
{
    /**
     * Classify the age of the actual native H60B observation, not the time
     * GaugeIQ last downloaded or stored it. H60B is expected on a 30-minute
     * cadence; allow a 15-minute delivery margin before reporting a delay.
     *
     * ONLINE: <=45 minutes; DELAYED: 46-90; STALE: 91-180; OFFLINE: >180
     * minutes, invalid timestamps, or timestamps more than 15 minutes ahead.
     */
    public static function observationHealth(string $validAt, ?int $now = null): array
    {
        $timestamp = strtotime($validAt);
        $now ??= time();
        if ($timestamp === false || $timestamp > $now + 900) {
            return ['status' => 'offline', 'age_seconds' => null];
        }
        $age = max(0, $now - $timestamp);
        $status = match (true) {
            $age <= 45 * 60 => 'online',
            $age <= 90 * 60 => 'delayed',
            $age <= 180 * 60 => 'stale',
            default => 'offline',
        };
        return ['status' => $status, 'age_seconds' => $age];
    }

    private const SOURCE_PALETTE = [
        [0.0, [255, 255, 204]],
        [2.0, [199, 233, 180]],
        [5.0, [127, 205, 187]],
        [10.0, [65, 182, 196]],
        [15.0, [29, 145, 192]],
        [20.0, [34, 94, 168]],
        [30.0, [37, 52, 148]],
        [50.0, [8, 29, 88]],
    ];

    /**
     * Classify one opaque source-palette pixel using the same H60B colour
     * ramp calibration already used by GaugeIQ's precipitation tile styling.
     *
     * Returns null for transparent pixels and estimated rates below 0.2 mm/h.
     * Positive rain is returned as one of: light, moderate, heavy, very_heavy, extreme.
     */
    public static function classifySourcePixel(int $red, int $green, int $blue, int $alpha = 0): ?string
    {
        if ($alpha >= 127) {
            return null;
        }
        foreach ([$red, $green, $blue, $alpha] as $channel) {
            if ($channel < 0 || $channel > 255) {
                throw new InvalidArgumentException('H60B pixel channels must be between 0 and 255.');
            }
        }

        $rgb = [(float)$red, (float)$green, (float)$blue];
        $bestError = INF;
        $estimatedRate = 0.0;
        $palette = self::SOURCE_PALETTE;

        for ($index = 0, $last = count($palette) - 1; $index < $last; $index++) {
            [$valueA, $colourA] = $palette[$index];
            [$valueB, $colourB] = $palette[$index + 1];
            $delta = [
                $colourB[0] - $colourA[0],
                $colourB[1] - $colourA[1],
                $colourB[2] - $colourA[2],
            ];
            $denominator = ($delta[0] ** 2) + ($delta[1] ** 2) + ($delta[2] ** 2);
            $fraction = $denominator > 0.0
                ? (($rgb[0] - $colourA[0]) * $delta[0] +
                    ($rgb[1] - $colourA[1]) * $delta[1] +
                    ($rgb[2] - $colourA[2]) * $delta[2]) / $denominator
                : 0.0;
            $fraction = max(0.0, min(1.0, $fraction));
            $projected = [
                $colourA[0] + $fraction * $delta[0],
                $colourA[1] + $fraction * $delta[1],
                $colourA[2] + $fraction * $delta[2],
            ];
            $error = (($rgb[0] - $projected[0]) ** 2) +
                (($rgb[1] - $projected[1]) ** 2) +
                (($rgb[2] - $projected[2]) ** 2);
            if ($error < $bestError) {
                $bestError = $error;
                $estimatedRate = $valueA + $fraction * ($valueB - $valueA);
            }
        }

        // WMS tiles can contain opaque background, labels or edge pixels.
        // Reject colours that do not sit close to the calibrated H60B ramp
        // instead of accidentally interpreting every opaque colour as rain.
        if ($bestError > 1800.0) {
            return null;
        }

        // Ignore trace/background values: GaugeIQ only treats 0.2 mm/h or
        // greater as measurable rain. This also prevents the H60B 0.0
        // palette colour from being painted as a false light-rain area.
        if ($estimatedRate < 0.2) {
            return null;
        }

        return match (true) {
            $estimatedRate <= 1.0 => 'light',
            $estimatedRate <= 2.0 => 'moderate',
            $estimatedRate <= 5.0 => 'heavy',
            $estimatedRate <= 10.0 => 'very_heavy',
            default => 'extreme',
        };
    }

    /**
     * Convert the centre of a pixel in an XYZ Web Mercator tile to WGS84.
     *
     * Pixel coordinates are zero-based and width/height may differ for
     * non-square source images, although production H60B tiles are square.
     *
     * @return array{latitude: float, longitude: float}
     */
    public static function tilePixelToCoordinates(
        int $zoom,
        int $tileX,
        int $tileY,
        int $pixelX,
        int $pixelY,
        int $width,
        int $height
    ): array {
        if ($zoom < 0 || $zoom > 20) {
            throw new InvalidArgumentException('Unsupported Web Mercator zoom.');
        }
        $tileCount = 1 << $zoom;
        if ($tileX < 0 || $tileX >= $tileCount || $tileY < 0 || $tileY >= $tileCount) {
            throw new InvalidArgumentException('Tile coordinates are outside the XYZ matrix.');
        }
        if ($width < 1 || $height < 1 || $pixelX < 0 || $pixelX >= $width ||
            $pixelY < 0 || $pixelY >= $height) {
            throw new InvalidArgumentException('Pixel coordinates are outside the source image.');
        }

        $world = 20037508.342789244;
        $tileSpan = (2.0 * $world) / $tileCount;
        $mercatorX = -$world + ($tileX * $tileSpan) + (($pixelX + 0.5) / $width) * $tileSpan;
        $mercatorY = $world - ($tileY * $tileSpan) - (($pixelY + 0.5) / $height) * $tileSpan;
        $earthRadius = 6378137.0;

        return [
            'latitude' => rad2deg(atan(sinh($mercatorY / $earthRadius))),
            'longitude' => rad2deg($mercatorX / $earthRadius),
        ];
    }

    /**
     * Read a cached original H60B PNG tile and yield geolocated categorical
     * rain pixels. Sampling every few pixels keeps the hourly analysis bounded
     * while retaining useful footprint geometry at the production zoom.
     *
     * @return Generator<int, array{latitude: float, longitude: float, intensity: string}>
     */
    public static function sourceTilePixels(
        string $png,
        int $zoom,
        int $tileX,
        int $tileY,
        int $sampleStride = 4
    ): Generator {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecolorat') ||
            !function_exists('imagecolorsforindex')) {
            throw new RuntimeException('PHP GD is required for H60B image analysis.');
        }
        if ($sampleStride < 1 || $sampleStride > 32) {
            throw new InvalidArgumentException('H60B image sample stride must be between 1 and 32.');
        }
        $image = @imagecreatefromstring($png);
        if ($image === false) {
            throw new RuntimeException('The cached H60B source tile is not a valid image.');
        }
        $width = imagesx($image);
        $height = imagesy($image);
        try {
            for ($pixelY = 0; $pixelY < $height; $pixelY += $sampleStride) {
                for ($pixelX = 0; $pixelX < $width; $pixelX += $sampleStride) {
                    $colour = imagecolorsforindex($image, imagecolorat($image, $pixelX, $pixelY));
                    $intensity = self::classifySourcePixel(
                        (int)$colour['red'],
                        (int)$colour['green'],
                        (int)$colour['blue'],
                        (int)$colour['alpha']
                    );
                    if ($intensity === null) {
                        continue;
                    }
                    $coordinates = self::tilePixelToCoordinates(
                        $zoom,
                        $tileX,
                        $tileY,
                        $pixelX,
                        $pixelY,
                        $width,
                        $height
                    );
                    yield $coordinates + ['intensity' => $intensity];
                }
            }
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * Analyse all cached precipitation tiles belonging to one observed frame.
     * Tile records contain path, zoom, x and y. Only the original H60B source
     * PNG is read; the separately styled map PNG is never used as input.
     */
    public static function analyseFrameTiles(
        array $tiles,
        string $observationTime,
        float $targetLatitude,
        float $targetLongitude,
        int $sampleStride = 4,
        float $maximumDistanceKm = 600.0,
        float $clusterRadiusKm = 80.0
    ): array {
        $timestamp = strtotime($observationTime);
        if ($timestamp === false || $tiles === []) {
            throw new InvalidArgumentException('A valid H60B observation time and at least one tile are required.');
        }

        $pixels = (static function () use ($tiles, $sampleStride): Generator {
            foreach ($tiles as $tile) {
                if (!is_array($tile) || !is_string($tile['path'] ?? null) ||
                    !is_file($tile['path']) ||
                    !is_numeric($tile['zoom'] ?? null) ||
                    !is_numeric($tile['x'] ?? null) ||
                    !is_numeric($tile['y'] ?? null)) {
                    continue;
                }
                $png = file_get_contents($tile['path']);
                if (!is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                    continue;
                }
                yield from self::sourceTilePixels(
                    $png,
                    (int)$tile['zoom'],
                    (int)$tile['x'],
                    (int)$tile['y'],
                    $sampleStride
                );
            }
        })();

        return [
            'time' => gmdate('c', $timestamp),
            'footprint' => self::summariseWetPixels(
                $pixels,
                $targetLatitude,
                $targetLongitude,
                $maximumDistanceKm,
                $clusterRadiusKm
            ),
        ];
    }

    /**
     * Summarise the nearest observed precipitation footprint from geolocated
     * H60B pixels. Pixel intensity is categorical; no synthetic mm/h value is
     * created. The local cluster is anchored to the nearest wet pixel so a
     * distant storm elsewhere in the image cannot pull the centroid away.
     *
     * Each pixel must contain latitude, longitude and an intensity band.
     */
    public static function summariseWetPixels(
        iterable $pixels,
        float $targetLatitude,
        float $targetLongitude,
        float $maximumDistanceKm = 600.0,
        float $clusterRadiusKm = 80.0
    ): ?array {
        if (!is_finite($maximumDistanceKm) || $maximumDistanceKm <= 0.0 ||
            !is_finite($clusterRadiusKm) || $clusterRadiusKm <= 0.0) {
            throw new InvalidArgumentException('Rain footprint search distances must be positive and finite.');
        }

        $nearest = null;
        $candidates = [];
        foreach ($pixels as $pixel) {
            if (!is_array($pixel) ||
                !is_numeric($pixel['latitude'] ?? null) ||
                !is_numeric($pixel['longitude'] ?? null)) {
                continue;
            }
            $intensity = (string)($pixel['intensity'] ?? '');
            if (!in_array($intensity, ['light', 'moderate', 'heavy', 'very_heavy', 'extreme'], true)) {
                continue;
            }
            $latitude = (float)$pixel['latitude'];
            $longitude = (float)$pixel['longitude'];
            $distance = self::distanceKm($targetLatitude, $targetLongitude, $latitude, $longitude);
            if ($distance > $maximumDistanceKm) {
                continue;
            }
            $candidate = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'distance_km' => $distance,
                'intensity' => $intensity,
            ];
            $candidates[] = $candidate;
            if ($nearest === null || $distance < $nearest['distance_km']) {
                $nearest = $candidate;
            }
        }
        if ($nearest === null) {
            return null;
        }

        $weights = ['light' => 1, 'moderate' => 2, 'heavy' => 3, 'very_heavy' => 4, 'extreme' => 5];
        $weightTotal = 0.0;
        $latitudeTotal = 0.0;
        $longitudeTotal = 0.0;
        $intensityCounts = array_fill_keys(array_keys($weights), 0);
        $clusterCount = 0;
        foreach ($candidates as $candidate) {
            $clusterDistance = self::distanceKm(
                $nearest['latitude'],
                $nearest['longitude'],
                $candidate['latitude'],
                $candidate['longitude']
            );
            if ($clusterDistance > $clusterRadiusKm) {
                continue;
            }
            $weight = (float)$weights[$candidate['intensity']];
            $weightTotal += $weight;
            $latitudeTotal += $candidate['latitude'] * $weight;
            $longitudeTotal += $candidate['longitude'] * $weight;
            $intensityCounts[$candidate['intensity']]++;
            $clusterCount++;
        }
        if ($clusterCount === 0 || $weightTotal <= 0.0) {
            return null;
        }

        arsort($intensityCounts);
        return [
            'nearest_latitude' => $nearest['latitude'],
            'nearest_longitude' => $nearest['longitude'],
            'nearest_distance_km' => round($nearest['distance_km'], 1),
            'nearest_bearing_degrees' => round(self::bearingDegrees(
                $targetLatitude,
                $targetLongitude,
                $nearest['latitude'],
                $nearest['longitude']
            ), 1),
            'nearest_intensity' => $nearest['intensity'],
            'centroid_latitude' => $latitudeTotal / $weightTotal,
            'centroid_longitude' => $longitudeTotal / $weightTotal,
            'pixel_count' => $clusterCount,
            'dominant_intensity' => (string)array_key_first($intensityCounts),
        ];
    }

    /**
     * Track the nearest footprint through chronological observed frames.
     * Arrival is only estimated when the tracked footprint is moving towards
     * the configured location with a plausible, sufficiently consistent
     * velocity. The confidence value reflects observation count and heading
     * consistency, not a probability of rain.
     */
    public static function trackFrames(array $frames, float $targetLatitude, float $targetLongitude): array
    {
        $usable = [];
        foreach ($frames as $frame) {
            if (!is_array($frame) || !is_array($frame['footprint'] ?? null)) {
                continue;
            }
            $timestamp = strtotime((string)($frame['time'] ?? ''));
            $footprint = $frame['footprint'];
            if ($timestamp === false ||
                !is_numeric($footprint['centroid_latitude'] ?? null) ||
                !is_numeric($footprint['centroid_longitude'] ?? null)) {
                continue;
            }
            $usable[] = [
                'timestamp' => $timestamp,
                'latitude' => (float)$footprint['centroid_latitude'],
                'longitude' => (float)$footprint['centroid_longitude'],
            ];
        }
        usort($usable, static fn(array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);
        if (count($usable) < 2) {
            return [
                'status' => 'insufficient_observations',
                'observations' => count($usable),
                'confidence' => 'low',
                'movement_bearing_degrees' => null,
                'speed_kmh' => null,
                'closing_speed_kmh' => null,
                'distance_km' => null,
                'arrival_minutes' => null,
            ];
        }

        $bearings = [];
        $speeds = [];
        for ($index = 1; $index < count($usable); $index++) {
            $previous = $usable[$index - 1];
            $current = $usable[$index];
            $hours = ($current['timestamp'] - $previous['timestamp']) / 3600.0;
            // Do not bridge long outages with a misleading straight-line track.
            if ($hours <= 0.0 || $hours > 1.5) {
                continue;
            }
            $distance = self::distanceKm(
                $previous['latitude'],
                $previous['longitude'],
                $current['latitude'],
                $current['longitude']
            );
            $speeds[] = $distance / $hours;
            if ($distance > 0.5) {
                $bearings[] = self::bearingDegrees(
                    $previous['latitude'],
                    $previous['longitude'],
                    $current['latitude'],
                    $current['longitude']
                );
            }
        }
        if ($speeds === [] || $bearings === []) {
            return [
                'status' => 'stationary_or_unresolved',
                'observations' => count($usable),
                'confidence' => 'low',
                'movement_bearing_degrees' => null,
                'speed_kmh' => 0.0,
                'closing_speed_kmh' => null,
                'distance_km' => round(self::distanceKm(
                    $usable[count($usable) - 1]['latitude'],
                    $usable[count($usable) - 1]['longitude'],
                    $targetLatitude,
                    $targetLongitude
                ), 1),
                'arrival_minutes' => null,
            ];
        }

        $sinTotal = 0.0;
        $cosTotal = 0.0;
        foreach ($bearings as $bearing) {
            $sinTotal += sin(deg2rad($bearing));
            $cosTotal += cos(deg2rad($bearing));
        }
        $movementBearing = fmod(rad2deg(atan2($sinTotal, $cosTotal)) + 360.0, 360.0);
        $directionConsistency = hypot($sinTotal, $cosTotal) / count($bearings);
        $speed = array_sum($speeds) / count($speeds);
        $latest = $usable[count($usable) - 1];
        $distanceToTarget = self::distanceKm(
            $latest['latitude'],
            $latest['longitude'],
            $targetLatitude,
            $targetLongitude
        );
        $bearingToTarget = self::bearingDegrees(
            $latest['latitude'],
            $latest['longitude'],
            $targetLatitude,
            $targetLongitude
        );
        $angleDifference = deg2rad(min(
            abs($movementBearing - $bearingToTarget),
            360.0 - abs($movementBearing - $bearingToTarget)
        ));
        $closingSpeed = $speed * cos($angleDifference);

        $confidence = 'low';
        if (count($bearings) >= 3 && $directionConsistency >= 0.85 && $speed >= 5.0 && $speed <= 120.0) {
            $confidence = 'high';
        } elseif (count($bearings) >= 2 && $directionConsistency >= 0.65 && $speed >= 3.0 && $speed <= 150.0) {
            $confidence = 'medium';
        }

        $arrivalMinutes = null;
        $estimatedTravelHours = $closingSpeed > 0.0 ? $distanceToTarget / $closingSpeed : INF;
        if ($closingSpeed >= 5.0 && $distanceToTarget <= 600.0 &&
            $estimatedTravelHours <= 6.0 && $confidence !== 'low') {
            $arrivalMinutes = (int)round($estimatedTravelHours * 60.0);
        }

        return [
            'status' => $arrivalMinutes === null ? 'movement_detected' : 'approaching',
            'observations' => count($usable),
            'confidence' => $confidence,
            'direction_consistency' => round($directionConsistency, 3),
            'movement_bearing_degrees' => round($movementBearing, 1),
            'speed_kmh' => round($speed, 1),
            'closing_speed_kmh' => round($closingSpeed, 1),
            'distance_km' => round($distanceToTarget, 1),
            'arrival_minutes' => $arrivalMinutes,
        ];
    }

    public static function distanceKm(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        foreach ([$latitudeA, $latitudeB] as $latitude) {
            if (!is_finite($latitude) || $latitude < -90.0 || $latitude > 90.0) {
                throw new InvalidArgumentException('Latitude is outside the WGS84 range.');
            }
        }
        foreach ([$longitudeA, $longitudeB] as $longitude) {
            if (!is_finite($longitude) || $longitude < -180.0 || $longitude > 180.0) {
                throw new InvalidArgumentException('Longitude is outside the WGS84 range.');
            }
        }

        $latA = deg2rad($latitudeA);
        $latB = deg2rad($latitudeB);
        $deltaLat = $latB - $latA;
        $deltaLon = deg2rad($longitudeB - $longitudeA);
        $a = (sin($deltaLat / 2.0) ** 2) +
            cos($latA) * cos($latB) * (sin($deltaLon / 2.0) ** 2);
        return 6371.0088 * 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    }

    public static function bearingDegrees(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $latA = deg2rad($latitudeA);
        $latB = deg2rad($latitudeB);
        $deltaLon = deg2rad($longitudeB - $longitudeA);
        $bearing = rad2deg(atan2(
            sin($deltaLon) * cos($latB),
            cos($latA) * sin($latB) - sin($latA) * cos($latB) * cos($deltaLon)
        ));
        return fmod($bearing + 360.0, 360.0);
    }
}
