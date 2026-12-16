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
     * Returns null for transparent pixels, otherwise one of:
     * light, moderate, heavy, very_heavy, extreme.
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
