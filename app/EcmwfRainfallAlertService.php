<?php
declare(strict_types=1);

require_once __DIR__ . '/PushService.php';

/**
 * Sends opt-in notifications from the same ECMWF IFS model and 0.3-degree
 * regional grid used by the dashboard radar card.
 */
final class EcmwfRainfallAlertService
{
    private const GRID_SIZE = 7;
    private const GRID_STEP = 0.3;
    private const RAIN_THRESHOLD_MM = 0.2;
    private const LOOKAHEAD_HOURS = 2;
    private const COOLDOWN_SECONDS = 10800;

    public function __construct(private PDO $db, private array $config)
    {
    }

    public function evaluateLocation(int $locationId): void
    {
        if (!in_array($locationId, [1, 2], true)) {
            throw new InvalidArgumentException('Unsupported GaugeIQ location.');
        }

        $suffix = $locationId === 2 ? '_location_2' : '';
        if ($this->setting('ecmwf_rainfall_alert_enabled' . $suffix, '0') !== '1') {
            return;
        }

        $savedRadius = trim($this->setting('ecmwf_rainfall_alert_radius_km' . $suffix, '33.4'));
        // Accept legacy saved values during rollout: 15→0, 50→33.4, 100→66.8.
        $radius = match ($savedRadius) {
            '0', '0.0', '15' => 0.0,
            '33.4', '50' => 33.4,
            '66.8', '100' => 66.8,
            default => 33.4,
        };

        try {
            [$latitude, $longitude] = $this->coordinates($locationId);
            $payload = $this->fetchForecast($latitude, $longitude);
            $match = self::findRainfall($payload, $latitude, $longitude, $radius);

            $this->saveSetting('ecmwf_rainfall_alert_last_checked_at' . $suffix, gmdate('c'));
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, '');

            if ($match === null) {
                $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, 'Checked ECMWF IFS: no forecast rain of 0.2 mm or more within ' . self::radiusLabel($radius) . ' km during the next two hours.');
                return;
            }

            $lastAlert = $this->setting('ecmwf_rainfall_alert_last_alert_at' . $suffix, '');
            $cooldownRemaining = self::cooldownRemainingSeconds($lastAlert);
            if ($cooldownRemaining > 0) {
                $remainingMinutes = (int)ceil($cooldownRemaining / 60);
                $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, 'Rain detected within ' . self::radiusLabel($radius) . ' km; notification cooldown active for ' . $remainingMinutes . ' more minute(s).');
                return;
            }

            $locationName = $locationId === 2
                ? $this->setting('second_location_name', 'Location 2')
                : $this->setting('location_name', (string)($this->config['pressure']['location_name'] ?? 'your location'));
            $lead = max(0, (int)$match['lead_hours']);
            $message = 'ECMWF IFS forecasts ' . number_format((float)$match['precipitation_mm'], 1) .
                ' mm of rain about ' . ($lead === 0 ? 'now' : 'in ' . $lead . ' hour(s)') .
                ', approximately ' . (int)round((float)$match['distance_km']) . ' km from ' .
                ($locationName !== '' ? $locationName : 'your location') . '.';

            $url = rtrim((string)($this->config['app']['base_url'] ?? ''), '/') . '/index.php?location=' . $locationId;
            $result = (new PushService($this->config, $this->db))->sendDetailed('GaugeIQ ECMWF rainfall outlook', $message, $url);
            $sent = (int)($result['sent'] ?? 0);
            $subscriptions = (int)($result['subscriptions'] ?? 0);

            if ($sent > 0) {
                $this->saveSetting('ecmwf_rainfall_alert_last_alert_at' . $suffix, gmdate('c'));
                $status = 'Sent ECMWF rainfall alert to ' . $sent . ' device(s): ' . $message;
            } elseif ($subscriptions === 0) {
                $status = 'Rain detected, but no devices are subscribed to push notifications.';
            } else {
                $status = 'Rain detected, but push delivery failed for all subscribed devices.';
            }
            $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, $status);
        } catch (Throwable $error) {
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, $error->getMessage());
            $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, 'ECMWF rainfall check failed; the next scheduled monitor will retry.');
            throw $error;
        }
    }

    private static function radiusLabel(float $radiusKm): string
    {
        return $radiusKm === 0.0 ? '0' : number_format($radiusKm, 1, '.', '');
    }

    public static function cooldownRemainingSeconds(string $lastAlertAt, ?int $now = null): int
    {
        if ($lastAlertAt === '') {
            return 0;
        }
        try {
            $lastTimestamp = (new DateTimeImmutable($lastAlertAt))->getTimestamp();
        } catch (Throwable) {
            return 0;
        }
        return max(0, self::COOLDOWN_SECONDS - (($now ?? time()) - $lastTimestamp));
    }

    /**
     * Pure forecast evaluator, also used by the regression tests.
     * The API response must contain the 49 point responses returned by
     * Open-Meteo's comma-separated multi-coordinate request.
     */
    public static function findRainfall(array $payload, float $centreLatitude, float $centreLongitude, float $radiusKm): ?array
    {
        $points = array_is_list($payload) ? $payload : [$payload];
        if (count($points) !== self::GRID_SIZE * self::GRID_SIZE) {
            throw new RuntimeException('ECMWF IFS returned an incomplete 7×7 rainfall alert grid.');
        }

        $referenceTimes = $points[0]['hourly']['time'] ?? null;
        $referenceRain = $points[0]['hourly']['precipitation'] ?? null;
        if (!is_array($referenceTimes) || !is_array($referenceRain) || $referenceTimes === []) {
            throw new RuntimeException('ECMWF IFS returned no hourly precipitation forecast.');
        }

        $now = time();
        $best = null;
        foreach ($points as $index => $point) {
            $hourly = $point['hourly'] ?? [];
            $times = $hourly['time'] ?? [];
            $rain = $hourly['precipitation'] ?? [];
            if (!is_array($times) || !is_array($rain)) {
                continue;
            }

            $x = $index % self::GRID_SIZE;
            $y = intdiv($index, self::GRID_SIZE);
            $pointLatitude = $centreLatitude + ($y - 3) * self::GRID_STEP;
            $pointLongitude = $centreLongitude + ($x - 3) * self::GRID_STEP / max(0.2, cos(deg2rad($centreLatitude)));
            $distance = self::distanceKm($centreLatitude, $centreLongitude, $pointLatitude, $pointLongitude);
            if ($distance > $radiusKm) {
                continue;
            }

            foreach ($times as $hourIndex => $time) {
                if (!is_string($time) || !isset($rain[$hourIndex]) || !is_numeric($rain[$hourIndex])) {
                    continue;
                }
                $timestamp = strtotime(str_ends_with($time, 'Z') ? $time : $time . 'Z');
                if ($timestamp === false || $timestamp < $now - 300 || $timestamp > $now + (self::LOOKAHEAD_HOURS * 3600)) {
                    continue;
                }
                $amount = max(0.0, (float)$rain[$hourIndex]);
                if ($amount < self::RAIN_THRESHOLD_MM) {
                    continue;
                }
                $leadHours = max(0, (int)ceil(($timestamp - $now) / 3600));
                if ($best === null || $amount > $best['precipitation_mm']) {
                    $best = [
                        'precipitation_mm' => $amount,
                        'distance_km' => $distance,
                        'lead_hours' => $leadHours,
                        'forecast_time' => $time,
                    ];
                }
            }
        }
        return $best;
    }

    private function fetchForecast(float $latitude, float $longitude): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('ECMWF rainfall alerts require PHP cURL.');
        }

        $latitudes = [];
        $longitudes = [];
        for ($y = 0; $y < self::GRID_SIZE; $y++) {
            for ($x = 0; $x < self::GRID_SIZE; $x++) {
                $latitudes[] = $latitude + ($y - 3) * self::GRID_STEP;
                $longitudes[] = $longitude + ($x - 3) * self::GRID_STEP / max(0.2, cos(deg2rad($latitude)));
            }
        }

        $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
            'latitude' => implode(',', $latitudes),
            'longitude' => implode(',', $longitudes),
            'hourly' => 'precipitation',
            'models' => 'ecmwf_ifs',
            'forecast_hours' => 3,
            'timezone' => 'UTC',
        ]);
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Could not initialise ECMWF IFS rainfall request.');
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: GaugeIQ/1.0'],
        ]);
        $response = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($response === false) {
            throw new RuntimeException('ECMWF IFS rainfall request failed: ' . ($error !== '' ? $error : 'network error') . ($status > 0 ? ' (HTTP ' . $status . ')' : '') . '.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('ECMWF IFS rainfall request returned HTTP ' . $status . '.');
        }
        $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        return is_array($data) ? $data : throw new RuntimeException('ECMWF IFS rainfall response was invalid.');
    }

    private function coordinates(int $locationId): array
    {
        if ($locationId === 2) {
            $latitude = $this->setting('second_location_latitude', '');
            $longitude = $this->setting('second_location_longitude', '');
        } else {
            $settings = [];
            $query = $this->db->query("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('active_location_latitude','active_location_longitude','location_latitude','location_longitude')");
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $settings[(string)$row['key']] = trim((string)$row['value']);
            }
            if (($settings['active_location_latitude'] ?? '') !== '' && ($settings['active_location_longitude'] ?? '') !== '') {
                $latitude = $settings['active_location_latitude'];
                $longitude = $settings['active_location_longitude'];
            } elseif (($settings['location_latitude'] ?? '') !== '' && ($settings['location_longitude'] ?? '') !== '') {
                $latitude = $settings['location_latitude'];
                $longitude = $settings['location_longitude'];
            } else {
                $latitude = (string)($this->config['pressure']['latitude'] ?? '');
                $longitude = (string)($this->config['pressure']['longitude'] ?? '');
            }
        }

        if (!is_numeric($latitude) || !is_numeric($longitude) ||
            (float)$latitude < -90 || (float)$latitude > 90 ||
            (float)$longitude < -180 || (float)$longitude > 180) {
            throw new RuntimeException('Selected GaugeIQ location coordinates are missing or invalid for ECMWF rainfall alerts.');
        }
        return [(float)$latitude, (float)$longitude];
    }

    private function setting(string $key, string $fallback): string
    {
        $query = $this->db->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $query->execute([$key]);
        $value = $query->fetchColumn();
        return $value === false ? $fallback : (string)$value;
    }

    private function saveSetting(string $key, string $value): void
    {
        $sqlite = strtolower((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $sql = $sqlite
            ? 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`'
            : 'INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
        $this->db->prepare($sql)->execute([$key, $value]);
    }

    private static function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0088;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return $earthRadius * 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    }
}
