<?php
declare(strict_types=1);

/**
 * Builds independent ECMWF and H60B forecast views plus their time/space
 * intersection. Source payloads are read-only inputs; no blended rain rate is
 * manufactured. H60B projection is a short-lead translation using its tracked
 * motion vector and is explicitly unavailable when tracking is unreliable.
 */
final class RainfallPredictionService
{
    public const WET_THRESHOLD_MM_PER_HOUR = 0.2;
    public const OVERLAP_TOLERANCE_KM = 20.0;
    public const MIN_LEAD_HOURS = 3.0;
    public const MAX_LEAD_HOURS = 6.0;
    public const MAX_OBSERVATION_AGE_SECONDS = 5400;

    private const INTENSITIES = ['light', 'moderate', 'heavy', 'very_heavy', 'extreme'];

    public static function build(
        array $ecmwf,
        array $h60bObservedFrames,
        array $motion,
        float $targetLatitude,
        float $targetLongitude,
        ?int $now = null
    ): array {
        $now ??= time();
        $ecmwfFrames = [];
        foreach (($ecmwf['frames'] ?? []) as $frame) {
            if (!is_array($frame)) {
                continue;
            }
            $timestamp = strtotime((string)($frame['time'] ?? ''));
            if ($timestamp === false || $timestamp <= $now || $timestamp > $now + 6 * 3600) {
                continue;
            }
            $ecmwfFrames[] = self::normaliseEcmwfFrame($frame, $targetLatitude, $targetLongitude);
        }

        $ecmwfView = $ecmwf;
        $ecmwfView['source'] = 'ECMWF IFS independent forecast';
        $ecmwfView['status'] = $ecmwfFrames === [] ? 'no_future_frames' : (string)($ecmwf['status'] ?? 'forecast');
        $ecmwfView['frames'] = $ecmwfFrames;
        $ecmwfView['note'] = 'Independent ECMWF forecast. It is not represented as an observation.';

        $latest = self::latestFrame($h60bObservedFrames);
        $observationTimestamp = is_array($latest) ? strtotime((string)($latest['time'] ?? '')) : false;
        $motionReliable = self::hasReliableMotion($motion);
        $observationFresh = $observationTimestamp !== false
            && $observationTimestamp <= $now + 300
            && $observationTimestamp >= $now - self::MAX_OBSERVATION_AGE_SECONDS;

        $modelFrames = [];
        $combinedFrames = [];
        $failureStatus = !$observationFresh
            ? 'h60b_observation_stale'
            : (!$motionReliable ? 'insufficient_h60b_motion' : 'no_time_matched_overlap');

        if ($observationFresh && $motionReliable && is_array($latest)) {
            $observedCells = self::validH60bCells($latest['rain_cells'] ?? []);

            // Forecast comparisons use ECMWF's actual three-hour valid-time
            // cadence and the six-hour model horizon, not arbitrary +1h/+2h
            // snapshots. The independent H60B model remains separately labelled
            // and is projected at those valid times without using ECMWF rain data.
            $projectionTimes = [];
            foreach ($ecmwfFrames as $ecmwfFrame) {
                $validAt = strtotime((string)$ecmwfFrame['time']);
                if ($validAt === false || $validAt <= $now || $validAt <= $observationTimestamp) {
                    continue;
                }
                $leadHours = ($validAt - $observationTimestamp) / 3600.0;
                if ($leadHours >= self::MIN_LEAD_HOURS && $leadHours <= self::MAX_LEAD_HOURS) {
                    $projectionTimes[$validAt] = $leadHours;
                }
            }
            // Keep the independent H60B forecast useful if ECMWF has no future
            // frames available; its own projection does not require ECMWF.
            if ($projectionTimes === []) {
                foreach ([3.0, 6.0] as $leadHours) {
                    $validAt = $observationTimestamp + (int)round($leadHours * 3600);
                    if ($validAt > $now) {
                        $projectionTimes[$validAt] = $leadHours;
                    }
                }
            }
            ksort($projectionTimes);
            foreach ($projectionTimes as $validAt => $leadHours) {
                $projected = self::projectCells($observedCells, $motion, $leadHours, $targetLatitude, $targetLongitude);
                $modelFrames[] = self::summariseFrame(gmdate('c', (int)$validAt), $projected);
            }

            // The combined predictor is evaluated only at ECMWF's actual
            // forecast valid times, never against a neighbouring time step.
            foreach ($ecmwfFrames as $ecmwfFrame) {
                $validAt = strtotime((string)$ecmwfFrame['time']);
                if ($validAt === false || $validAt <= $now || $validAt <= $observationTimestamp) {
                    continue;
                }
                $leadHours = ($validAt - $observationTimestamp) / 3600.0;
                if ($leadHours < self::MIN_LEAD_HOURS || $leadHours > self::MAX_LEAD_HOURS) {
                    continue;
                }
                $projected = self::projectCells($observedCells, $motion, $leadHours, $targetLatitude, $targetLongitude);
                $ecmwfCells = is_array($ecmwfFrame['rain_cells'] ?? null) ? $ecmwfFrame['rain_cells'] : [];
                $overlaps = [];
                foreach ($projected as $hCell) {
                    $nearestEcmwf = null;
                    $nearestSeparation = INF;
                    foreach ($ecmwfCells as $eCell) {
                        if (!is_array($eCell) || !is_numeric($eCell['latitude'] ?? null) || !is_numeric($eCell['longitude'] ?? null)) {
                            continue;
                        }
                        $rate = $eCell['precipitation_mm_per_hour'] ?? $eCell['raw_precipitation_mm'] ?? null;
                        if (!is_numeric($rate) || (float)$rate < self::WET_THRESHOLD_MM_PER_HOUR) {
                            continue;
                        }
                        $separation = self::distanceKm(
                            (float)$hCell['latitude'],
                            (float)$hCell['longitude'],
                            (float)$eCell['latitude'],
                            (float)$eCell['longitude']
                        );
                        if ($separation < $nearestSeparation) {
                            $nearestSeparation = $separation;
                            $nearestEcmwf = $eCell;
                        }
                    }
                    if ($nearestEcmwf === null || $nearestSeparation > self::OVERLAP_TOLERANCE_KM) {
                        continue;
                    }
                    $overlaps[] = array_merge($hCell, [
                        'h60b_rainfall_mm_per_hour' => (float)$hCell['rainfall_mm_per_hour'],
                        'ecmwf_precipitation_mm_per_hour' => (float)($nearestEcmwf['precipitation_mm_per_hour'] ?? $nearestEcmwf['raw_precipitation_mm'] ?? 0.0),
                        'agreement_distance_km' => round($nearestSeparation, 2),
                    ]);
                }
                $combinedFrames[] = self::summariseFrame($ecmwfFrame['time'], $overlaps);
            }
        }

        $modelView = [
            'schema_version' => 3,
            'source' => 'EUMETSAT H-SAF H60B · GaugeIQ modelled projection',
            'status' => $modelFrames !== [] ? 'forecast' : $failureStatus,
            'updated_at' => gmdate('c', $now),
            'observation_time' => is_array($latest) ? (string)($latest['time'] ?? '') : null,
            'motion' => $motion,
            'frames' => $modelFrames,
            'note' => 'GaugeIQ projection of the latest native H60B wet pixels using the measured H60B movement vector. Short-lead model estimate, not a new satellite observation.',
        ];

        $hasOverlap = false;
        foreach ($combinedFrames as $frame) {
            if (($frame['rain_cells'] ?? []) !== []) {
                $hasOverlap = true;
                break;
            }
        }
        $combinedView = [
            'schema_version' => 1,
            'source' => 'GaugeIQ combined ECMWF + EUMETSAT H60B model',
            'status' => $hasOverlap ? 'agreement' : $failureStatus,
            'updated_at' => gmdate('c', $now),
            'observation_time' => is_array($latest) ? (string)($latest['time'] ?? '') : null,
            'motion' => $motion,
            'overlap_tolerance_km' => self::OVERLAP_TOLERANCE_KM,
            'frames' => $combinedFrames,
            'rain_footprint_trend' => self::trendFromMotion($motion),
            'forecast_consistency' => $hasOverlap ? 'spatial_time_agreement' : 'no_agreement',
            'summary' => $hasOverlap
                ? 'GaugeIQ has identified forecast rain cells where the projected H60B footprint and ECMWF forecast overlap in space and time.'
                : self::statusMessage($failureStatus),
            'note' => 'Only same-time spatial overlaps are plotted. No recorded-rain vote and no blended precipitation rate are used.',
        ];

        return ['ecmwf' => $ecmwfView, 'h60b_model' => $modelView, 'combined' => $combinedView];
    }

    private static function latestFrame(array $frames): ?array
    {
        $usable = array_values(array_filter($frames, static fn($frame): bool => is_array($frame) && strtotime((string)($frame['time'] ?? '')) !== false));
        usort($usable, static fn(array $a, array $b): int => strtotime((string)$b['time']) <=> strtotime((string)$a['time']));
        return $usable[0] ?? null;
    }

    private static function hasReliableMotion(array $motion): bool
    {
        return in_array((string)($motion['confidence'] ?? 'low'), ['medium', 'high'], true)
            && (int)($motion['observations'] ?? 0) >= 3
            && is_numeric($motion['movement_bearing_degrees'] ?? null)
            && is_numeric($motion['speed_kmh'] ?? null)
            && (float)$motion['speed_kmh'] >= 1.0
            && (float)$motion['speed_kmh'] <= 150.0
            && (string)($motion['status'] ?? '') !== 'no_current_wet_footprint';
    }

    private static function validH60bCells(mixed $cells): array
    {
        if (!is_array($cells)) {
            return [];
        }
        return array_values(array_filter($cells, static function ($cell): bool {
            return is_array($cell)
                && is_numeric($cell['latitude'] ?? null)
                && is_numeric($cell['longitude'] ?? null)
                && is_numeric($cell['rainfall_mm_per_hour'] ?? null)
                && (float)$cell['rainfall_mm_per_hour'] >= self::WET_THRESHOLD_MM_PER_HOUR
                && in_array((string)($cell['intensity'] ?? ''), self::INTENSITIES, true);
        }));
    }

    private static function projectCells(array $observedCells, array $motion, float $leadHours, float $targetLatitude, float $targetLongitude): array
    {
        $projected = [];
        foreach ($observedCells as $cell) {
            $point = self::destination(
                (float)$cell['latitude'],
                (float)$cell['longitude'],
                (float)$motion['movement_bearing_degrees'],
                (float)$motion['speed_kmh'] * $leadHours
            );
            $distance = self::distanceKm($targetLatitude, $targetLongitude, $point['latitude'], $point['longitude']);
            if ($distance > 50.0) {
                continue;
            }
            $projected[] = array_merge($cell, [
                'latitude' => round($point['latitude'], 5),
                'longitude' => round($point['longitude'], 5),
                'distance_km' => round($distance, 2),
                'bearing_degrees' => round(self::bearingDegrees($targetLatitude, $targetLongitude, $point['latitude'], $point['longitude']), 2),
                'projection_lead_hours' => round($leadHours, 3),
            ]);
        }
        return $projected;
    }

    private static function normaliseEcmwfFrame(array $frame, float $targetLatitude, float $targetLongitude): array
    {
        $cells = [];
        foreach (($frame['rain_cells'] ?? []) as $cell) {
            if (!is_array($cell) || !is_numeric($cell['latitude'] ?? null) || !is_numeric($cell['longitude'] ?? null)) {
                continue;
            }
            $rate = $cell['precipitation_mm_per_hour'] ?? $cell['raw_precipitation_mm'] ?? null;
            if (!is_numeric($rate) || (float)$rate < self::WET_THRESHOLD_MM_PER_HOUR) {
                continue;
            }
            $latitude = (float)$cell['latitude'];
            $longitude = (float)$cell['longitude'];
            $cells[] = [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'distance_km' => round(self::distanceKm($targetLatitude, $targetLongitude, $latitude, $longitude), 2),
                'bearing_degrees' => round(self::bearingDegrees($targetLatitude, $targetLongitude, $latitude, $longitude), 2),
                'intensity' => self::intensityForRate((float)$rate),
                'rainfall_mm_per_hour' => (float)$rate,
                'precipitation_mm_per_hour' => (float)$rate,
            ];
        }
        $normalised = $frame;
        $normalised['rain_cells'] = $cells;
        return $normalised;
    }

    private static function summariseFrame(string $time, array $cells): array
    {
        usort($cells, static fn(array $a, array $b): int => (float)$a['distance_km'] <=> (float)$b['distance_km']);
        $nearest = $cells[0] ?? null;
        return [
            'time' => $time,
            'scan_type' => 'forecast',
            'wet_cells' => count($cells),
            'nearest_rain_km' => $nearest === null ? null : (float)$nearest['distance_km'],
            'nearest_rain_precipitation_mm_per_hour' => $nearest === null ? null : (float)$nearest['rainfall_mm_per_hour'],
            'nearest_wet_distance_km' => $nearest === null ? null : (float)$nearest['distance_km'],
            'nearest_wet_intensity' => $nearest['intensity'] ?? null,
            'rain_cells' => $cells,
        ];
    }

    private static function intensityForRate(float $rate): string
    {
        return match (true) {
            $rate >= 10.0 => 'extreme',
            $rate >= 5.0 => 'very_heavy',
            $rate >= 2.0 => 'heavy',
            $rate >= 1.0 => 'moderate',
            default => 'light',
        };
    }

    private static function trendFromMotion(array $motion): string
    {
        $closing = is_numeric($motion['closing_speed_kmh'] ?? null) ? (float)$motion['closing_speed_kmh'] : null;
        if ($closing !== null && $closing >= 5.0) return 'closing';
        if ($closing !== null && $closing <= -5.0) return 'receding';
        return 'not_assessed';
    }

    private static function statusMessage(string $status): string
    {
        return match ($status) {
            'insufficient_h60b_motion' => 'GaugeIQ cannot confirm a combined rain footprint because H60B movement tracking is not sufficiently reliable.',
            'h60b_observation_stale' => 'GaugeIQ cannot project H60B rain because the latest native observation is stale.',
            default => 'No same-time spatial overlap was found between the projected H60B footprint and ECMWF forecast cells.',
        };
    }

    private static function destination(float $latitude, float $longitude, float $bearingDegrees, float $distanceKm): array
    {
        $earthRadiusKm = 6371.0088;
        $angularDistance = $distanceKm / $earthRadiusKm;
        $bearing = deg2rad($bearingDegrees);
        $lat1 = deg2rad($latitude);
        $lon1 = deg2rad($longitude);
        $lat2 = asin(sin($lat1) * cos($angularDistance) + cos($lat1) * sin($angularDistance) * cos($bearing));
        $lon2 = $lon1 + atan2(
            sin($bearing) * sin($angularDistance) * cos($lat1),
            cos($angularDistance) - sin($lat1) * sin($lat2)
        );
        return [
            'latitude' => rad2deg($lat2),
            'longitude' => fmod(rad2deg($lon2) + 540.0, 360.0) - 180.0,
        ];
    }

    private static function distanceKm(float $latA, float $lonA, float $latB, float $lonB): float
    {
        $lat1 = deg2rad($latA);
        $lat2 = deg2rad($latB);
        $dLat = $lat2 - $lat1;
        $dLon = deg2rad($lonB - $lonA);
        $a = sin($dLat / 2.0) ** 2 + cos($lat1) * cos($lat2) * sin($dLon / 2.0) ** 2;
        return 6371.0088 * 2.0 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    }

    private static function bearingDegrees(float $latA, float $lonA, float $latB, float $lonB): float
    {
        $lat1 = deg2rad($latA);
        $lat2 = deg2rad($latB);
        $dLon = deg2rad($lonB - $lonA);
        return fmod(rad2deg(atan2(
            sin($dLon) * cos($lat2),
            cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($dLon)
        )) + 360.0, 360.0);
    }
}
