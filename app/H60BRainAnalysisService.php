<?php
declare(strict_types=1);

require_once __DIR__ . '/H60BRainIntelligence.php';
require_once __DIR__ . '/WeatherMapRegionSettings.php';

/**
 * Builds a location-specific Rain Intelligence snapshot from the exact
 * complete H60B observation set already published to the satellite map.
 *
 * This is intentionally a read-only consumer of the map's raw H60B cache:
 * it never downloads upstream data, changes display tiles, or publishes a
 * partial generation.
 */
final class H60BRainAnalysisService
{
    public function __construct(
        private PDO $pdo,
        private array $config,
        private string $cacheRoot
    ) {
    }

    public function refresh(int $locationId): array
    {
        if (!in_array($locationId, [1, 2], true)) {
            throw new InvalidArgumentException('Invalid GaugeIQ location.');
        }
        if (!is_dir($this->cacheRoot)) {
            throw new RuntimeException('EUMETSAT observation cache is unavailable.');
        }

        $coordinates = $this->locationCoordinates($locationId);
        if ($coordinates === null) {
            throw new RuntimeException('GaugeIQ location coordinates are not configured.');
        }
        [$latitude, $longitude] = $coordinates;
        $bounds = WeatherMapRegionSettings::get($this->pdo, $locationId, $this->config);
        $regionHash = hash('sha256', json_encode($bounds, JSON_THROW_ON_ERROR));
        $preparedDir = rtrim($this->cacheRoot, '/') . '/prepared';
        $publishedPath = $preparedDir . '/published-set-' . $regionHash . '.json';
        $published = is_file($publishedPath)
            ? json_decode((string)file_get_contents($publishedPath), true)
            : null;
        if (!is_array($published) || ($published['bounds'] ?? null) !== $bounds ||
            !is_array($published['frames'] ?? null) || count($published['frames']) !== 4) {
            throw new RuntimeException('No complete four-frame EUMETSAT observation set is published for this location.');
        }

        $coverage = $this->tileCoverage($bounds);
        $frames = [];
        foreach ($published['frames'] as $publishedFrame) {
            $time = (string)($publishedFrame['time'] ?? '');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $time, new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
                throw new RuntimeException('Published EUMETSAT frame has an invalid observation timestamp.');
            }
            $frameDirectory = rtrim($this->cacheRoot, '/') . '/' . $regionHash . '/' . $date->format('YmdHi');
            $tiles = [];
            foreach ($coverage as $tile) {
                $path = $frameDirectory . '/precipitation/' . $tile['zoom'] . '/' . $tile['x'] . '/' . $tile['y'] . '.png.raw-source.png';
                if (!$this->validPng($path, 1024)) {
                    throw new RuntimeException('Original H60B source tile is missing or invalid for ' . $time . ' (' . $tile['zoom'] . '/' . $tile['x'] . '/' . $tile['y'] . ').');
                }
                $tiles[] = [
                    'path' => $path,
                    'zoom' => $tile['zoom'],
                    'x' => $tile['x'],
                    'y' => $tile['y'],
                ];
            }
            $analysis = H60BRainIntelligence::analyseFrameTiles(
                $tiles,
                $time,
                $latitude,
                $longitude,
                2,
                600.0,
                80.0
            );

            // At zoom 2, a 1024px H60B tile represents roughly 8–10 km per
            // source pixel around southern Africa. A stride of 2 can skip a
            // narrow local rain cell, so rescan at native pixel resolution
            // whenever the coarse pass finds no footprint inside the radar's
            // 50 km display range.
            $coarseFootprint = $analysis['footprint'];
            if (!is_array($coarseFootprint) ||
                !is_numeric($coarseFootprint['nearest_distance_km'] ?? null) ||
                (float)$coarseFootprint['nearest_distance_km'] > 50.0) {
                $fineAnalysis = H60BRainIntelligence::analyseFrameTiles(
                    $tiles,
                    $time,
                    $latitude,
                    $longitude,
                    1,
                    600.0,
                    80.0
                );
                $fineFootprint = $fineAnalysis['footprint'];
                if (is_array($fineFootprint) &&
                    (!is_array($coarseFootprint) ||
                     (float)$fineFootprint['nearest_distance_km'] < (float)$coarseFootprint['nearest_distance_km'])) {
                    $analysis = $fineAnalysis;
                }
            }
            $frames[] = [
                'time' => $time,
                'footprint' => $analysis['footprint'],
            ];
        }

        $motionFrames = array_values(array_filter(
            $frames,
            static fn(array $frame): bool => is_array($frame['footprint'])
        ));
        $motion = H60BRainIntelligence::trackFrames($motionFrames, $latitude, $longitude);
        $wetFrames = count($motionFrames);
        $payload = [
            'source' => 'EUMETSAT H-SAF H60B precipitation observation',
            'method' => 'original H60B WMS source-palette classification and observed footprint tracking',
            'location_id' => $locationId,
            'location' => ['latitude' => $latitude, 'longitude' => $longitude],
            'published_at' => (string)($published['publishedAt'] ?? ''),
            'updated_at' => gmdate('c'),
            'frame_count' => count($frames),
            'wet_frame_count' => $wetFrames,
            'frames' => $frames,
            'motion' => $motion,
            'alert_eligible' => false,
        ];

        $key = $locationId === 2 ? 'h60b_rain_intelligence_location_2' : 'h60b_rain_intelligence';
        $this->saveSetting($key, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->saveSetting(
            $locationId === 2 ? 'h60b_rain_intelligence_updated_at_location_2' : 'h60b_rain_intelligence_updated_at',
            (string)$payload['updated_at']
        );

        return $payload;
    }

    private function locationCoordinates(int $locationId): ?array
    {
        $keys = $locationId === 2
            ? ['second_location_latitude', 'second_location_longitude']
            : ['active_location_latitude', 'active_location_longitude', 'location_latitude', 'location_longitude'];
        $query = $this->pdo->prepare(
            'SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN (' .
            implode(',', array_fill(0, count($keys), '?')) . ')'
        );
        $query->execute($keys);
        $stored = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stored[(string)$row['key']] = $row['value'];
        }
        if ($locationId === 2) {
            $latitude = $stored['second_location_latitude'] ?? null;
            $longitude = $stored['second_location_longitude'] ?? null;
        } else {
            $latitude = $stored['active_location_latitude'] ??
                $stored['location_latitude'] ?? ($this->config['pressure']['latitude'] ?? null);
            $longitude = $stored['active_location_longitude'] ??
                $stored['location_longitude'] ?? ($this->config['pressure']['longitude'] ?? null);
        }
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }
        $latitude = (float)$latitude;
        $longitude = (float)$longitude;
        if (!is_finite($latitude) || !is_finite($longitude) ||
            $latitude < -85.0 || $latitude > 85.0 ||
            $longitude < -180.0 || $longitude > 180.0) {
            throw new RuntimeException('GaugeIQ location coordinates are invalid.');
        }
        return [$latitude, $longitude];
    }

    private function tileCoverage(array $bounds): array
    {
        [$west, $south, $east, $north] = $bounds;
        $zoom = 2;
        $count = 1 << $zoom;
        $tileX = static fn(float $longitude): int => max(
            0,
            min($count - 1, (int)floor(($longitude + 180.0) / 360.0 * $count))
        );
        $tileY = static function (float $latitude) use ($count): int {
            $latitude = max(-85.05112878, min(85.05112878, $latitude));
            return max(0, min(
                $count - 1,
                (int)floor((1.0 - asinh(tan(deg2rad($latitude))) / M_PI) / 2.0 * $count)
            ));
        };
        $xMin = $tileX($west);
        $xMax = $tileX($east);
        $yMin = $tileY($north);
        $yMax = $tileY($south);
        $tiles = [];
        for ($x = $xMin; $x <= $xMax; $x++) {
            for ($y = $yMin; $y <= $yMax; $y++) {
                $tiles[] = ['zoom' => $zoom, 'x' => $x, 'y' => $y];
            }
        }
        return $tiles;
    }

    private function validPng(string $path, int $pixels): bool
    {
        if (!is_file($path) || (int)(filesize($path) ?: 0) <= 8 ||
            file_get_contents($path, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return false;
        }
        $size = @getimagesize($path);
        return is_array($size) && (int)$size[0] === $pixels && (int)$size[1] === $pixels;
    }

    private function saveSetting(string $key, string $value): void
    {
        $sql = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`'
            : 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
        $this->pdo->prepare($sql)->execute([$key, $value]);
    }
}
