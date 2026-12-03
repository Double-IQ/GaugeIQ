<?php
declare(strict_types=1);

/** Server-side coverage settings shared by the map APIs and scheduled decoder. */
final class WeatherMapRegionSettings
{
    public const DEFAULT_BOUNDS = [-25.0, -45.0, 60.0, 5.0];
    public const COVERAGE_WIDTH_KM = 4000.0;
    public const MAP_ASPECT_RATIO = 16.0 / 9.0;

    /** Derive a 4,000 km-wide, 16:9 footprint centred on the selected location. */
    public static function forCentre(float $latitude, float $longitude): array
    {
        if (!is_finite($latitude) || !is_finite($longitude) ||
            $latitude < -85.0 || $latitude > 85.0 ||
            $longitude < -180.0 || $longitude > 180.0) {
            throw new InvalidArgumentException('Weather-map centre coordinates are invalid.');
        }
        $kmPerDegree = 111.32;
        $halfHeightKm = (self::COVERAGE_WIDTH_KM / self::MAP_ASPECT_RATIO) / 2.0;
        $halfLatitude = $halfHeightKm / $kmPerDegree;
        $halfLongitude = (self::COVERAGE_WIDTH_KM / 2.0) /
            ($kmPerDegree * max(0.087, cos(deg2rad($latitude))));
        return self::validate([
            max(-180.0, $longitude - $halfLongitude),
            max(-85.0, $latitude - $halfLatitude),
            min(180.0, $longitude + $halfLongitude),
            min(85.0, $latitude + $halfLatitude),
        ]);
    }

    /** Resolve the selected GaugeIQ location and derive its kilometre footprint. */
    public static function forLocation(PDO $pdo, int $locationId, array $config = []): array
    {
        if (!in_array($locationId, [1, 2], true)) $locationId = 1;
        $keys = $locationId === 2
            ? ['second_location_latitude', 'second_location_longitude']
            : ['active_location_latitude', 'active_location_longitude', 'location_latitude', 'location_longitude'];
        $stmt = $pdo->prepare("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN (" . implode(',', array_fill(0, count($keys), '?')) . ")");
        $stmt->execute($keys);
        $stored = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $stored[(string)$row['key']] = $row['value'];
        if ($locationId === 2) {
            $latitude = $stored['second_location_latitude'] ?? null;
            $longitude = $stored['second_location_longitude'] ?? null;
        } else {
            $latitude = $stored['active_location_latitude'] ?? $stored['location_latitude'] ?? ($config['pressure']['latitude'] ?? null);
            $longitude = $stored['active_location_longitude'] ?? $stored['location_longitude'] ?? ($config['pressure']['longitude'] ?? null);
        }
        if (!is_numeric($latitude) || !is_numeric($longitude)) return self::DEFAULT_BOUNDS;
        return self::forCentre((float)$latitude, (float)$longitude);
    }

    public static function validate(array $bounds): array
    {
        if (array_is_list($bounds)) {
            if (count($bounds) !== 4) throw new InvalidArgumentException('Weather-map bounds must contain west, south, east and north.');
            [$west, $south, $east, $north] = $bounds;
        } else {
            [$west, $south, $east, $north] = [
                $bounds['west'] ?? null, $bounds['south'] ?? null,
                $bounds['east'] ?? null, $bounds['north'] ?? null
            ];
        }
        foreach ([$west, $south, $east, $north] as $value) {
            if (!is_numeric($value) || !is_finite((float)$value)) {
                throw new InvalidArgumentException('Weather-map bounds must be finite numbers.');
            }
        }
        $west=(float)$west; $south=(float)$south; $east=(float)$east; $north=(float)$north;
        if ($west < -180 || $east > 180 || $south < -85 || $north > 85 ||
            $west >= $east || $south >= $north) {
            throw new InvalidArgumentException('Weather-map bounds are outside the supported range.');
        }
        return [$west, $south, $east, $north];
    }

    public static function get(PDO $pdo, int $locationId, array $config = []): array
    {
        return self::forLocation($pdo, $locationId, $config);
    }

    /** Legacy saved bounds are intentionally ignored. */
    public static function getLegacy(PDO $pdo, int $locationId): array
    {
        if (!in_array($locationId, [1, 2], true)) $locationId = 1;
        $stmt=$pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $stmt->execute(['weather_map_region_bounds_location_'.$locationId]);
        $value=$stmt->fetchColumn();
        if (is_string($value)) {
            $decoded=json_decode($value, true);
            if (is_array($decoded)) {
                try { return self::validate($decoded); } catch (Throwable) {}
            }
        }
        return self::DEFAULT_BOUNDS;
    }

    public static function save(PDO $pdo, int $locationId, array $bounds): void
    {
        if (!in_array($locationId, [1, 2], true)) throw new InvalidArgumentException('Invalid GaugeIQ location.');
        $bounds=self::validate($bounds);
        $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql=$driver==='mysql'
            ? 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            : 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`';
        $stmt=$pdo->prepare($sql);
        $stmt->execute(['weather_map_region_bounds_location_'.$locationId, json_encode($bounds, JSON_THROW_ON_ERROR)]);
    }

    public static function cacheKey(string $url, string $variable, array $bounds): string
    {
        $bounds=self::validate($bounds);
        $signature=implode(',', array_map(static fn(float $v): string => sprintf('%.6F',$v), $bounds));
        return hash('sha256', $url.'|'.$variable.'|region-grid-v5|'.$signature);
    }
}