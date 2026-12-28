<?php
declare(strict_types=1);

/**
 * Evaluates the same Open-Meteo ECMWF IFS 0.25° forecast grid used by the
 * dashboard radar card. Alert state is location-scoped and failures never
 * change the ordinary pressure-monitor result.
 */
final class EcmwfRainfallAlertService
{
    private const GRID_SIZE = 7;
    private const GRID_STEP = 0.3;
    private const RAIN_THRESHOLD_MM = 0.2;
    private const COOLDOWN_SECONDS = 10800;

    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config,
        private readonly int $locationId = 1,
        private readonly ?Closure $forecastFetcher = null
    ) {
        if (!in_array($this->locationId, [1, 2], true)) {
            throw new InvalidArgumentException('Unsupported GaugeIQ location.');
        }
    }

    public function evaluate(): array
    {
        $suffix = $this->locationId === 2 ? '_location_2' : '';
        if ($this->setting('ecmwf_rainfall_alert_enabled' . $suffix, '0') !== '1') {
            return ['status' => 'disabled', 'sent' => 0];
        }

        $radius = (int)$this->setting('ecmwf_rainfall_alert_radius_km' . $suffix, '50');
        if (!in_array($radius, [15, 50, 100], true)) $radius = 50;

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $lastNotified = $this->setting('ecmwf_rainfall_alert_last_notified_at' . $suffix, '');
        if ($lastNotified !== '') {
            try {
                $lastTimestamp = (new DateTimeImmutable($lastNotified))->getTimestamp();
                $remaining = self::COOLDOWN_SECONDS - ($now->getTimestamp() - $lastTimestamp);
                if ($remaining > 0) {
                    $status = 'Rainfall alert cooldown active; next check in ' . (int)ceil($remaining / 60) . ' minute(s).';
                    $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, $status);
                    return ['status' => 'cooldown', 'sent' => 0];
                }
            } catch (Throwable) {
                // An invalid legacy timestamp must not suppress alerts indefinitely.
            }
        }

        [$latitude, $longitude] = $this->coordinates();
        $grid = self::buildGrid($latitude, $longitude);
        $points = $this->fetchForecast($grid);
        $match = self::findRainfallMatch($points, $grid, $latitude, $longitude, $radius, $now);
        $locationName = $this->setting(
            $this->locationId === 2 ? 'second_location_name' : 'location_name',
            $this->locationId === 2 ? 'Location 2' : (string)($this->config['pressure']['location_name'] ?? 'Location 1')
        );

        if ($match === null) {
            $status = 'Checked ECMWF IFS for the next two hours: no rainfall of ' .
                self::RAIN_THRESHOLD_MM . ' mm/h or more within ' . $radius . ' km.';
            $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, $status);
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, '');
            return ['status' => 'clear', 'sent' => 0];
        }

        $time = $match['time']->setTimezone(new DateTimeZone((string)($this->setting(
            $this->locationId === 2 ? 'location_timezone_location_2' : 'location_timezone',
            (string)($this->config['app']['timezone'] ?? 'UTC')
        ))));
        $body = sprintf(
            'ECMWF IFS forecasts %.1f mm/h of rain %s, about %.0f km from %s, within your %d km alert radius.',
            $match['precipitation'],
            $time->format('H:i'),
            $match['distance_km'],
            $locationName,
            $radius
        );
        $url = rtrim((string)$this->config['app']['base_url'], '/') .
            '/?location=' . $this->locationId . '#ecmwfIfsNowcast';

        $push = new PushService($this->config, $this->pdo);
        $result = $push->sendDetailed('ECMWF rainfall outlook', $body, $url);
        $sent = (int)($result['sent'] ?? 0);
        $subscriptions = (int)($result['subscriptions'] ?? 0);

        if ($sent > 0) {
            $this->saveSetting('ecmwf_rainfall_alert_last_notified_at' . $suffix, gmdate('c'));
            $status = 'ECMWF rainfall alert sent to ' . $sent . ' of ' . $subscriptions . ' subscribed device(s). ' . $body;
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, '');
        } elseif ($subscriptions === 0) {
            $status = 'Rainfall matched, but no devices are subscribed to push notifications.';
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, 'No push notification devices are subscribed.');
        } else {
            $status = 'Rainfall matched, but push delivery failed for all subscribed devices.';
            $this->saveSetting('ecmwf_rainfall_alert_last_error' . $suffix, $status);
        }
        $this->saveSetting('ecmwf_rainfall_alert_last_status' . $suffix, $status);
        return ['status' => $sent > 0 ? 'sent' : 'delivery_failed', 'sent' => $sent, 'subscriptions' => $subscriptions];
    }

    public static function buildGrid(float $latitude, float $longitude): array
    {
        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            throw new InvalidArgumentException('The selected GaugeIQ location coordinates are invalid.');
        }
        $grid = [];
        for ($y = 0; $y < self::GRID_SIZE; $y++) {
            for ($x = 0; $x < self::GRID_SIZE; $x++) {
                $grid[] = [
                    'latitude' => $latitude + ($y - 3) * self::GRID_STEP,
                    'longitude' => $longitude + ($x - 3) * self::GRID_STEP / max(0.2, cos(deg2rad($latitude))),
                ];
            }
        }
        return $grid;
    }

    public static function distanceKm(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $earthRadiusKm = 6371.0088;
        $latDelta = deg2rad($latitudeB - $latitudeA);
        $lonDelta = deg2rad($longitudeB - $longitudeA);
        $a = sin($latDelta / 2) ** 2 +
            cos(deg2rad($latitudeA)) * cos(deg2rad($latitudeB)) * sin($lonDelta / 2) ** 2;
        return 2 * $earthRadiusKm * asin(min(1.0, sqrt($a)));
    }

    public static function findRainfallMatch(
        array $points,
        array $grid,
        float $latitude,
        float $longitude,
        int $radiusKm,
        DateTimeImmutable $now
    ): ?array {
        if (count($points) !== self::GRID_SIZE * self::GRID_SIZE || count($grid) !== self::GRID_SIZE * self::GRID_SIZE) {
            throw new RuntimeException('ECMWF IFS returned an incomplete 7 × 7 forecast grid.');
        }
        $hourStart = intdiv($now->getTimestamp(), 3600) * 3600;
        $latestAllowed = $hourStart + 7200;
        $best = null;
        foreach ($points as $index => $point) {
            $distance = self::distanceKm($latitude, $longitude, $grid[$index]['latitude'], $grid[$index]['longitude']);
            if ($distance > $radiusKm) continue;
            $hourly = $point['hourly'] ?? null;
            if (!is_array($hourly) || !is_array($hourly['time'] ?? null) || !is_array($hourly['precipitation'] ?? null)) {
                throw new RuntimeException('ECMWF IFS response is missing hourly precipitation values.');
            }
            foreach ($hourly['time'] as $hourIndex => $timeValue) {
                $amount = $hourly['precipitation'][$hourIndex] ?? null;
                if (!is_numeric($amount)) continue;
                try {
                    $time = new DateTimeImmutable((string)$timeValue, new DateTimeZone('UTC'));
                } catch (Throwable) {
                    continue;
                }
                $timestamp = $time->getTimestamp();
                if ($timestamp < $hourStart || $timestamp > $latestAllowed || (float)$amount < self::RAIN_THRESHOLD_MM) continue;
                if ($best === null || (float)$amount > $best['precipitation'] ||
                    ((float)$amount === $best['precipitation'] && $timestamp < $best['time']->getTimestamp())) {
                    $best = [
                        'time' => $time,
                        'precipitation' => (float)$amount,
                        'distance_km' => $distance,
                        'grid_index' => $index,
                    ];
                }
            }
        }
        return $best;
    }

    private function coordinates(): array
    {
        if ($this->locationId === 2) {
            $stmt = $this->pdo->prepare("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('second_location_latitude', 'second_location_longitude')");
            $stmt->execute();
            $settings = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $settings[(string)$row['key']] = (string)$row['value'];
            $latitude = trim($settings['second_location_latitude'] ?? '');
            $longitude = trim($settings['second_location_longitude'] ?? '');
            if ($latitude === '' || $longitude === '') throw new RuntimeException('Location 2 coordinates are incomplete.');
            return [(float)$latitude, (float)$longitude];
        }
        $stmt = $this->pdo->prepare("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('active_location_latitude', 'active_location_longitude', 'location_latitude', 'location_longitude')");
        $stmt->execute();
        $settings = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $settings[(string)$row['key']] = (string)$row['value'];
        [$latitude, $longitude] = PressureService::resolveLocationCoordinates($settings, $this->config);
        return [(float)$latitude, (float)$longitude];
    }

    private function fetchForecast(array $grid): array
    {
        if ($this->forecastFetcher !== null) return ($this->forecastFetcher)($grid);
        if (!function_exists('curl_init')) throw new RuntimeException('cURL is required for ECMWF IFS rainfall alerts.');
        $params = [
            'latitude' => implode(',', array_column($grid, 'latitude')),
            'longitude' => implode(',', array_column($grid, 'longitude')),
            'hourly' => 'precipitation',
            'models' => 'ecmwf_ifs',
            'forecast_hours' => '4',
            'timezone' => 'UTC',
        ];
        $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $curl = curl_init($url);
        if ($curl === false) throw new RuntimeException('Unable to initialise the ECMWF IFS forecast request.');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: GaugeIQ/1.0'],
        ]);
        $body = curl_exec($curl);
        $error = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('ECMWF IFS rainfall forecast request failed' . ($error !== '' ? ': ' . $error : ' (HTTP ' . $status . ')') . '.');
        }
        $decoded = json_decode((string)$body, true, 512, JSON_THROW_ON_ERROR);
        $points = array_is_list($decoded) ? $decoded : [$decoded];
        if (count($points) !== self::GRID_SIZE * self::GRID_SIZE) throw new RuntimeException('ECMWF IFS returned an incomplete 7 × 7 forecast grid.');
        return $points;
    }

    private function setting(string $key, string $fallback = ''): string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $fallback : (string)$value;
    }

    private function saveSetting(string $key, string $value): void
    {
        if (strtolower((string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite') {
            $stmt = $this->pdo->prepare('INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`');
        } else {
            $stmt = $this->pdo->prepare('INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
        }
        $stmt->execute([$key, $value]);
    }
}
