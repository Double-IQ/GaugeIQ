<?php
declare(strict_types=1);

/**
 * Fuses time-aligned rain evidence without treating unlike source values as
 * interchangeable millimetres. ECMWF is model guidance, stored Open-Meteo
 * history is a provider observation estimate (not a physical rain gauge), and
 * H60B is a native satellite rainfall-rate and quality-index observation.
 */
final class RainConfirmationService
{
    public const WET_THRESHOLD_MM_PER_HOUR = 0.2;
    private const WEIGHTS = ['ecmwf' => 40, 'recorded' => 40, 'h60b' => 20];
    private const MAX_SOURCE_AGE_SECONDS = 3 * 3600;

    public function __construct(private readonly PDO $pdo, private readonly int $locationId = 1)
    {
        if (!in_array($locationId, [1, 2], true)) {
            throw new InvalidArgumentException('Unsupported GaugeIQ location.');
        }
    }

    public function refresh(): array
    {
        $now = time();
        $nowcast = $this->settingJson($this->key('weather_map_rainfall_nowcast'));
        $h60b = $this->settingJson($this->key('h60b_rain_intelligence'));
        $observations = $this->recentRecordedRainfall($now);

        $ecmwf = $this->ecmwfEvidence($nowcast, $now);
        $recorded = $this->recordedEvidence($observations, $now);
        $satellite = $this->h60bEvidence($h60b, $now);
        $result = self::evaluateEvidence($ecmwf, $recorded, $satellite, $now);
        $result['location_id'] = $this->locationId;
        $result['updated_at'] = gmdate('c', $now);
        $result['method'] = 'time-aligned weighted evidence; source values are normalised independently';
        $result['weights_percent'] = self::WEIGHTS;

        $json = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $key = $this->key('rain_confirmation');
        $sql = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`'
            : 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
        $this->pdo->prepare($sql)->execute([$key, $json]);
        return $result;
    }

    /**
     * Pure fusion function, exposed for deterministic tests and backtesting.
     * Each source is either unavailable (null) or carries a 0-100 evidence score.
     */
    public static function evaluateEvidence(?array $ecmwf, ?array $recorded, ?array $h60b, ?int $now = null): array
    {
        $now ??= time();
        $sources = [];
        foreach (['ecmwf' => $ecmwf, 'recorded' => $recorded, 'h60b' => $h60b] as $name => $source) {
            if ($source === null || !is_numeric($source['score'] ?? null)) {
                $sources[$name] = ['available' => false, 'weight_percent' => self::WEIGHTS[$name], 'score' => null, 'weighted_points' => null];
                continue;
            }
            $score = max(0.0, min(100.0, (float)$source['score']));
            $sources[$name] = $source + [];
            $sources[$name]['available'] = true;
            $sources[$name]['weight_percent'] = self::WEIGHTS[$name];
            $sources[$name]['score'] = round($score, 1);
            $sources[$name]['weighted_points'] = round($score * self::WEIGHTS[$name] / 100.0, 1);
        }

        $availableWeight = 0;
        $weightedTotal = 0.0;
        $supporting = [];
        foreach ($sources as $name => $source) {
            if (!$source['available']) continue;
            $availableWeight += self::WEIGHTS[$name];
            $weightedTotal += (float)$source['weighted_points'];
            if (in_array($name, ['ecmwf', 'recorded'], true) &&
                is_numeric($source['rate_mm_per_hour'] ?? null)) {
                if ((float)$source['rate_mm_per_hour'] >= self::WET_THRESHOLD_MM_PER_HOUR) $supporting[] = $name;
            } elseif ((float)$source['score'] >= 20.0) {
                $supporting[] = $name;
            }
        }
        // Keep the agreed 40/40/20 denominator fixed. Missing sources
        // contribute no points but remain explicitly marked unavailable;
        // never renormalise one source into an apparent 100% consensus.
        $score = $availableWeight > 0 ? round($weightedTotal, 1) : null;

        $recordedRate = $recorded !== null && is_numeric($recorded['rate_mm_per_hour'] ?? null)
            ? (float)$recorded['rate_mm_per_hour'] : null;
        $ecmwfRate = $ecmwf !== null && is_numeric($ecmwf['rate_mm_per_hour'] ?? null)
            ? (float)$ecmwf['rate_mm_per_hour'] : null;
        $recordedWet = $recordedRate !== null && $recordedRate >= self::WET_THRESHOLD_MM_PER_HOUR;
        $ecmwfWet = $ecmwfRate !== null && $ecmwfRate >= self::WET_THRESHOLD_MM_PER_HOUR;

        $status = 'insufficient_evidence';
        $intensity = 'unconfirmed';
        if ($availableWeight > 0) {
            $status = 'no_rain_signal';
            if (count($supporting) === 3 && $recordedWet) {
                $status = 'strong_corroboration';
            } elseif (count($supporting) >= 2 && $recordedWet) {
                $status = 'corroborated_rain';
            } elseif ($recordedWet) {
                $status = 'rain_recorded';
            } elseif (count($supporting) >= 2) {
                // ECMWF plus satellite can suggest rain, but without the
                // recorded series it is not confirmation that rain fell.
                $status = 'possible_rain';
            } elseif (count($supporting) === 1) {
                $status = $supporting[0] === 'h60b' ? 'satellite_signal_only' : ($supporting[0] === 'ecmwf' ? 'model_guidance_only' : 'single_source_signal');
            }
        }

        // Intensity is deliberately conservative: satellite colour alone can
        // never promote a rain call. Heavy requires both model guidance and
        // the independent recorded-rain series to support a high rate.
        if ($recordedWet) $intensity = 'light';
        if ($recordedWet && $ecmwfWet && $recordedRate >= 2.0 && $ecmwfRate >= 2.0) $intensity = 'moderate';
        if ($recordedWet && $ecmwfWet && $recordedRate >= 5.0 && $ecmwfRate >= 5.0) $intensity = 'heavy';
        if ($recordedWet && $ecmwfWet && $recordedRate >= 10.0 && $ecmwfRate >= 10.0) $intensity = 'very_heavy';

        return [
            'status' => $status,
            'intensity' => $intensity,
            'weighted_score' => $score,
            'available_weight_percent' => $availableWeight,
            'supporting_sources' => $supporting,
            'rain_threshold_mm_per_hour' => self::WET_THRESHOLD_MM_PER_HOUR,
            'sources' => $sources,
            'interpretation' => 'A weighted evidence score is not a probability of rain. ECMWF is forecast guidance; recorded rainfall is Open-Meteo provider history, not a physical local rain gauge; H60B is a native satellite-derived rainfall rate and quality index, with nearest-pixel distance retained separately.',
            'evaluated_at' => gmdate('c', $now),
        ];
    }

    private function ecmwfEvidence(?array $payload, int $now): ?array
    {
        $frame = is_array($payload['current_frame'] ?? null) ? $payload['current_frame'] : null;
        if ($frame === null) return null;
        $timestamp = strtotime((string)($frame['time'] ?? ''));
        $rate = $frame['local_precipitation_mm_per_hour'] ?? null;
        if ($timestamp === false || $now - $timestamp > self::MAX_SOURCE_AGE_SECONDS ||
            $timestamp > $now + 900 || !is_numeric($rate)) return null;
        $rate = max(0.0, (float)$rate);
        return [
            'score' => self::rateScore($rate),
            'rate_mm_per_hour' => round($rate, 2),
            'valid_at' => gmdate('c', $timestamp),
            'source' => 'ECMWF IFS model guidance',
        ];
    }

    private function recordedEvidence(array $rows, int $now): ?array
    {
        if ($rows === []) return null;
        $total = 0.0;
        $count = 0;
        $latest = null;
        foreach ($rows as $row) {
            if (!is_numeric($row['rainfall_mm'] ?? null)) continue;
            $value = max(0.0, (float)$row['rainfall_mm']);
            $total += $value;
            $count++;
            $timestamp = strtotime((string)($row['observed_at'] ?? ''));
            if ($timestamp !== false) $latest = $latest === null ? $timestamp : max($latest, $timestamp);
        }
        if ($count === 0 || $latest === null || $now - $latest > 90 * 60) return null;
        // Open-Meteo's current "rain" value represents the preceding hour.
        // Use only the latest stored value: summing consecutive cron samples
        // would double-count overlapping one-hour windows.
        $rate = $total;
        return [
            'score' => self::rateScore($rate),
            // Keep the unrounded rate for threshold decisions. Display
            // formatting belongs in the UI; rounding 0.1999 to 0.200 here
            // would incorrectly promote sub-threshold rainfall to "wet".
            'rate_mm_per_hour' => $rate,
            'accumulation_mm_1h' => round($total, 3),
            'interval_hours' => 1,
            'sample_count' => $count,
            'latest_observation_at' => gmdate('c', $latest),
            'source' => 'GaugeIQ stored Open-Meteo rainfall history',
        ];
    }

    private function h60bEvidence(?array $payload, int $now): ?array
    {
        // Rendered WMS RGB pixels are not measurements. Only the native
        // NetCDF rr/qind path is allowed to contribute H60B evidence.
        if ($payload === null ||
            ($payload['numeric_rainfall_available'] ?? false) !== true ||
            ($payload['measurement_source'] ?? '') !== 'native_netcdf') {
            return null;
        }

        $native = is_array($payload['native_observation'] ?? null)
            ? $payload['native_observation']
            : null;
        if ($native === null) return null;
        $timestamp = strtotime((string)($native['valid_at'] ?? ''));
        if ($timestamp === false || $now - $timestamp > self::MAX_SOURCE_AGE_SECONDS ||
            $timestamp > $now + 900) {
            return null;
        }

        $nearest = is_array($native['nearest_wet_pixel'] ?? null)
            ? $native['nearest_wet_pixel']
            : null;
        if ($nearest === null) {
            return [
                'score' => 0.0,
                'nearest_distance_km' => null,
                'rainfall_rate_mm_per_hour' => null,
                'quality_index_percent' => null,
                'valid_at' => gmdate('c', $timestamp),
                'source' => 'EUMETSAT H-SAF H60B native NetCDF rr/qind',
                'note' => 'Native grid is current and contains no measurable wet pixel within the configured search radius.',
            ];
        }

        $distance = max(0.0, (float)($nearest['distance_km'] ?? 0.0));
        $rate = max(0.0, (float)($nearest['rainfall_mm_per_hour'] ?? 0.0));
        $quality = is_numeric($nearest['quality_index_percent'] ?? null)
            ? max(0.0, min(100.0, (float)$nearest['quality_index_percent']))
            : null;
        if ($rate < self::WET_THRESHOLD_MM_PER_HOUR || $quality === null) {
            return null;
        }

        $intensity = match (true) {
            $rate <= 1.0 => 'light',
            $rate <= 2.0 => 'moderate',
            $rate <= 5.0 => 'heavy',
            $rate <= 10.0 => 'very_heavy',
            default => 'extreme',
        };
        $proximity = $distance <= 15.0 ? 1.0 : max(0.0, (50.0 - $distance) / 35.0);
        // qind is a quality index, not a probability. It reduces the
        // influence of low-quality pixels without changing their measured rr.
        $qualityFactor = $quality / 100.0;
        $score = round(self::rateScore($rate) * $proximity * $qualityFactor, 1);

        return [
            'score' => $score,
            'nearest_distance_km' => round($distance, 2),
            'intensity' => $intensity,
            'rainfall_rate_mm_per_hour' => round($rate, 2),
            'quality_index_percent' => round($quality, 1),
            'quality_status' => $quality >= 70.0 ? 'high' : ($quality >= 50.0 ? 'moderate' : 'low'),
            'valid_at' => gmdate('c', $timestamp),
            'source' => 'EUMETSAT H-SAF H60B native NetCDF rr/qind',
            'note' => 'Measured native rainfall rate with the nearest pixel quality index and distance retained separately.',
        ];
    }

    private function recentRecordedRainfall(int $now): array
    {
        $cutoff = $now - 3 * 3600;
        $query = $this->pdo->prepare(
            "SELECT observed_at, rainfall_mm, source FROM gaugeiq_pressure_readings
             WHERE location_id = ? ORDER BY observed_at DESC, id DESC LIMIT 24"
        );
        $query->execute([$this->locationId]);
        $rows = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $timestamp = strtotime((string)($row['observed_at'] ?? ''));
            if ($timestamp === false || $timestamp < $cutoff) continue;
            $source = (string)($row['source'] ?? '');
            if ($source !== '' && !str_starts_with($source, 'Open-Meteo')) continue;
            $rows[] = $row;
        }
        return $rows === [] ? [] : [$rows[0]];
    }

    private function settingJson(string $key): ?array
    {
        $query = $this->pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $query->execute([$key]);
        $value = $query->fetchColumn();
        if (!is_string($value) || $value === '') return null;
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function key(string $base): string
    {
        return $this->locationId === 2 ? $base . '_location_2' : $base;
    }

    private static function rateScore(float $rate): float
    {
        if (!is_finite($rate) || $rate < self::WET_THRESHOLD_MM_PER_HOUR) return 0.0;
        return min(100.0, ($rate / 5.0) * 100.0);
    }
}
