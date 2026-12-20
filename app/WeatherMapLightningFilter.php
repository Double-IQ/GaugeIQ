<?php
declare(strict_types=1);

/** Region and age filtering for the observed MTG-LI lightning feed. */
final class WeatherMapLightningFilter
{
    public const WINDOW_SECONDS = 1800;
    public const FUTURE_TOLERANCE_SECONDS = 60;
    public const COVERAGE_FUTURE_TOLERANCE_SECONDS = 120;
    public const EDGE_BUFFER_KM = 50.0;

    /** Keep feed health aligned with the same 30-minute window used for visible flashes. */
    public static function isFreshCoverageAge(int $ageSeconds): bool
    {
        return $ageSeconds >= -self::COVERAGE_FUTURE_TOLERANCE_SECONDS && $ageSeconds <= self::WINDOW_SECONDS;
    }

    /** Expand the selected map footprint by a small geodesic approximation. */
    public static function expandedBounds(array $bounds, float $bufferKm = self::EDGE_BUFFER_KM): array
    {
        [$west, $south, $east, $north] = WeatherMapRegionSettings::validate($bounds);
        if (!is_finite($bufferKm) || $bufferKm < 0.0 || $bufferKm > 250.0) {
            throw new InvalidArgumentException('Lightning region buffer is invalid.');
        }
        $centreLatitude = ($south + $north) / 2.0;
        $latitudeBuffer = $bufferKm / 111.32;
        $longitudeBuffer = $bufferKm / (111.32 * max(0.1, cos(deg2rad($centreLatitude))));
        return [
            max(-180.0, $west - $longitudeBuffer),
            max(-85.0, $south - $latitudeBuffer),
            min(180.0, $east + $longitudeBuffer),
            min(85.0, $north + $latitudeBuffer),
        ];
    }

    /** Keep only valid observed flashes inside the selected region and 30-minute window. */
    public static function filter(
        array $detections,
        array $bounds,
        ?DateTimeImmutable $now = null
    ): array {
        [$west, $south, $east, $north] = self::expandedBounds($bounds);
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $nowTimestamp = $now->getTimestamp();
        $result = [];

        foreach ($detections as $detection) {
            if (!is_array($detection) ||
                !isset($detection['time'], $detection['latitude'], $detection['longitude']) ||
                !is_numeric($detection['latitude']) || !is_numeric($detection['longitude'])) {
                continue;
            }
            $latitude = (float)$detection['latitude'];
            $longitude = (float)$detection['longitude'];
            if (!is_finite($latitude) || !is_finite($longitude) ||
                $latitude < -90.0 || $latitude > 90.0 ||
                $longitude < -180.0 || $longitude > 180.0 ||
                $latitude < $south || $latitude > $north ||
                $longitude < $west || $longitude > $east) {
                continue;
            }
            try {
                $stamp = new DateTimeImmutable((string)$detection['time']);
            } catch (Throwable) {
                continue;
            }
            $age = $nowTimestamp - $stamp->getTimestamp();
            if ($age < -self::FUTURE_TOLERANCE_SECONDS || $age > self::WINDOW_SECONDS) continue;
            $result[] = $detection;
        }
        return $result;
    }
}
