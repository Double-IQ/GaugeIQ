<?php
declare(strict_types=1);

require_once __DIR__ . '/H60BRainIntelligence.php';
require_once __DIR__ . '/H60BNativeGrid.php';
require_once __DIR__ . '/WeatherMapRegionSettings.php';

/**
 * Builds a location-specific Rain Intelligence snapshot from native H60B
 * NetCDF rainfall and quality data. The native grid is published by the
 * scheduled H-SAF inspection workflow and cached outside the public web root.
 *
 * If native data is delayed, this service retains a separately labelled WMS
 * visual-only diagnostic. Rendered WMS RGB values never enter numeric rain
 * confirmation.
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

        // Prefer the native H-SAF NetCDF rr/qind grid. Satellite View also
        // renders its rainfall layer from this same native source; WMS imagery
        // is reserved for cloud presentation and visual-only diagnostics.
        $nativeGridPath = $this->nativeGridPath();
        if ($nativeGridPath !== null) {
            // Search out to 600 km for storm-motion tracking. Rain confirmation
            // separately limits local H60B support to the nearest 50 km.
            $nativeResults = H60BNativeGrid::nearestWetPixels(
                $nativeGridPath,
                [$locationId => ['latitude' => $latitude, 'longitude' => $longitude]],
                600.0
            );
            $native = $nativeResults[$locationId] ?? null;
            if (is_array($native)) {
                $nearest = is_array($native['nearest_wet_pixel'] ?? null)
                    ? $native['nearest_wet_pixel']
                    : null;
                $footprint = null;
                if ($nearest !== null) {
                    $rate = (float)$nearest['rainfall_mm_per_hour'];
                    $intensity = match (true) {
                        $rate <= 1.0 => 'light',
                        $rate <= 2.0 => 'moderate',
                        $rate <= 5.0 => 'heavy',
                        $rate <= 10.0 => 'very_heavy',
                        default => 'extreme',
                    };
                    $footprint = [
                        'nearest_distance_km' => (float)$nearest['distance_km'],
                        'nearest_intensity' => $intensity,
                        'dominant_intensity' => $intensity,
                        'nearest_rainfall_mm_per_hour' => $rate,
                        'nearest_quality_index_percent' => $nearest['quality_index_percent'],
                        'pixel_count' => (int)$native['wet_pixels_within_radius'],
                        'centroid_latitude' => (float)$nearest['latitude'],
                        'centroid_longitude' => (float)$nearest['longitude'],
                        // Full local native NetCDF footprint, not just the nearest pixel.
                        'radar_pixels' => is_array($native['radar_pixels'] ?? null)
                            ? $native['radar_pixels']
                            : [],
                    ];
                }
                $observationTime = (string)$native['observation_time'];
                $currentFrame = [
                    'time' => $observationTime,
                    'footprint' => $footprint,
                    // Keep the observation's local search result even when it is dry.
                    'wet_pixels_within_radius' => (int)$native['wet_pixels_within_radius'],
                    'wet_pixel_count_global' => (int)$native['wet_pixel_count_global'],
                ];
                $key = $locationId === 2 ? 'h60b_rain_intelligence_location_2' : 'h60b_rain_intelligence';
                $frames = [];

                // Carry forward up to three earlier native observations, including
                // dry frames. The scan selector needs two real samples even when
                // either sample contains no rain; motion tracking filters dry frames
                // separately below and never interpolates missing observations.
                $previous = $this->loadSettingJson($key);
                if (($previous['measurement_source'] ?? '') === 'native_netcdf' &&
                    is_array($previous['frames'] ?? null)) {
                    $currentTimestamp = strtotime($observationTime) ?: 0;
                    foreach ($previous['frames'] as $previousFrame) {
                        if (!is_array($previousFrame)) {
                            continue;
                        }
                        $previousTimestamp = strtotime((string)($previousFrame['time'] ?? ''));
                        if ($previousTimestamp === false ||
                            $previousTimestamp >= $currentTimestamp ||
                            $previousTimestamp < $currentTimestamp - 3 * 3600) {
                            continue;
                        }
                        $frames[] = $previousFrame;
                    }
                }
                $frames[] = $currentFrame;
                usort($frames, static fn(array $a, array $b): int =>
                    (strtotime((string)($a['time'] ?? '')) ?: 0) <=>
                    (strtotime((string)($b['time'] ?? '')) ?: 0)
                );
                $frames = array_slice($frames, -4);
                $motionFrames = array_values(array_filter(
                    $frames,
                    static fn(array $frame): bool => is_array($frame['footprint'] ?? null)
                ));
                $motion = H60BRainIntelligence::trackFrames($motionFrames, $latitude, $longitude);
                $wetFrameCount = count($motionFrames);
                // A track from older wet frames is not a current movement signal
                // when the newest satellite observation is dry. Do not present
                // stale motion as "Moving away" after the footprint disappears.
                if ($footprint === null) {
                    $motion = [
                        'status' => 'no_current_wet_footprint',
                        'observations' => $wetFrameCount,
                        'confidence' => 'low',
                        'movement_bearing_degrees' => null,
                        'speed_kmh' => null,
                        'closing_speed_kmh' => null,
                        'distance_km' => null,
                        'arrival_minutes' => null,
                    ];
                }

                $payload = [
                    'source' => 'EUMETSAT H-SAF H60B native NetCDF observation',
                    'method' => 'native rr (mm/h) and qind (%) decoded from H60B NetCDF; nearest wet pixel within 600 km; local confirmation limited to 50 km',
                    'measurement_source' => 'native_netcdf',
                    'numeric_rainfall_available' => true,
                    'location_id' => $locationId,
                    'location' => ['latitude' => $latitude, 'longitude' => $longitude],
                    'published_at' => $observationTime,
                    'updated_at' => gmdate('c'),
                    'frame_count' => count($frames),
                    'wet_frame_count' => $wetFrameCount,
                    'frames' => $frames,
                    'motion' => $motion,
                    'native_observation' => [
                        'valid_at' => $observationTime,
                        'coverage_radius_km' => 600.0,
                        'wet_pixel_count_global' => (int)$native['wet_pixel_count_global'],
                        'wet_pixels_within_radius' => (int)$native['wet_pixels_within_radius'],
                        'nearest_wet_pixel' => $nearest,
                        'target_pixel' => null,
                    ],
                    'alert_eligible' => false,
                ];
                $this->saveSetting($key, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $this->saveSetting(
                    $locationId === 2 ? 'h60b_rain_intelligence_updated_at_location_2' : 'h60b_rain_intelligence_updated_at',
                    (string)$payload['updated_at']
                );
                return $payload;
            }
        }

        // Native data is not yet available (for example, the upstream FTP
        // publication is delayed). Keep the WMS-derived visual footprint for
        // map diagnostics, but mark it explicitly as non-numeric below.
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
            'method' => 'visual WMS source-palette classification only; not numeric rainfall',
            'measurement_source' => 'wms_rendered_image',
            'numeric_rainfall_available' => false,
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

    private function loadSettingJson(string $key): ?array
    {
        $query = $this->pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $query->execute([$key]);
        $value = $query->fetchColumn();
        if (!is_string($value) || $value === '') return null;
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Download the latest published native H60B grid from the private-to-app
     * data branch. The branch contains only the latest compressed observation.
     */
    private function nativeGridPath(): ?string
    {
        $directory = rtrim($this->cacheRoot, '/') . '/native';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            return null;
        }
        $path = $directory . '/latest.h60b.gz';
        if (is_file($path) && (int)(filemtime($path) ?: 0) >= time() - 10 * 60) {
            return $path;
        }

        $url = 'https://raw.githubusercontent.com/Double-IQ/GaugeIQ/h60b-data/latest.h60b.gz';
        $download = false;
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => 'GaugeIQ-H60B-Native-Grid/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if ($status === 200 && is_string($response)) $download = $response;
        } else {
            $context = stream_context_create([
                'http' => [
                    'timeout' => 25,
                    'follow_location' => 1,
                    'user_agent' => 'GaugeIQ-H60B-Native-Grid/1.0',
                ],
            ]);
            $download = @file_get_contents($url, false, $context);
        }
        if (is_string($download) && strlen($download) > 20 &&
            substr($download, 0, 2) === "\x1f\x8b") {
            $temporary = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
            if (file_put_contents($temporary, $download, LOCK_EX) === strlen($download) &&
                @rename($temporary, $path)) {
                return $path;
            }
            @unlink($temporary);
        }

        return is_file($path) && (int)(filemtime($path) ?: 0) >= time() - 3 * 3600
            ? $path
            : null;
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
