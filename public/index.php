<?php
declare(strict_types=1);

// HTML must be revalidated so installed PWAs receive current asset references.
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');

$config = $configPath = __DIR__ . '/../config/local.php';
if (!is_file($configPath)) {
    header('Location: install/');
    exit;
}
$config = require $configPath;
require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/Schema.php';
require __DIR__ . '/../app/PressureService.php';
require __DIR__ . '/../app/Version.php';
require __DIR__ . '/../app/AdminAuth.php';
require_once __DIR__ . '/../app/WeatherFormulaConfig.php';
require_once __DIR__ . '/../app/H60BRainIntelligence.php';
require_once __DIR__ . '/../app/RainfallPredictionService.php';
date_default_timezone_set($config['app']['timezone']);

$db = new Database($config);
AdminAuth::startSession();
$csrfToken = AdminAuth::csrfToken();
$pdo = $db->pdo();
migrateDatabase($pdo);
$secondLocationEnabled = false;
$secondLocationFlag = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = 'second_location_enabled' LIMIT 1");
$secondLocationFlag->execute();
$secondLocationEnabled = $secondLocationFlag->fetchColumn() === '1';
$locationId = (int)($_GET['location'] ?? 1);
if (!in_array($locationId, [1, 2], true) || ($locationId === 2 && !$secondLocationEnabled)) {
    $locationId = 1;
}
$locationStatusSuffix = $locationId === 2 ? '_location_2' : '';
$service = new PressureService($config, $pdo, $locationId);
function gaugeIqDashboardSetting(PDO $pdo, string $key): ?string {
    $stmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

$weatherFormulaValues = weatherFormulaValues($pdo);
$weatherFormulaJson = json_encode($weatherFormulaValues, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

$locationName = (string)$config['pressure']['location_name'];
$dashboardLatitude = (string)($config['pressure']['latitude'] ?? '');
$dashboardLongitude = (string)($config['pressure']['longitude'] ?? '');
$dashboardTimezone = (string)($config['app']['timezone'] ?? 'UTC');
$coordinateSettings = $pdo->prepare("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('active_location_latitude', 'active_location_longitude', 'active_location_name', 'active_location_timezone', 'location_latitude', 'location_longitude', 'location_name', 'second_location_latitude', 'second_location_longitude', 'second_location_name')");
$coordinateSettings->execute();
$storedCoordinates = [];
foreach ($coordinateSettings->fetchAll() as $coordinateSetting) {
    $storedCoordinates[(string)$coordinateSetting['key']] = (string)$coordinateSetting['value'];
}
if ($locationId === 2) {
    $dashboardLatitude = $storedCoordinates['second_location_latitude'] ?? '';
    $dashboardLongitude = $storedCoordinates['second_location_longitude'] ?? '';
    $locationName = $storedCoordinates['second_location_name'] ?? 'Location 2';
    $dashboardTimezone = gaugeIqDashboardSetting($pdo, 'location_timezone_location_2') ?? $dashboardTimezone;
    try { new DateTimeZone($dashboardTimezone); } catch (Throwable) { $dashboardTimezone = (string)($config['app']['timezone'] ?? 'UTC'); }
} else {
    $dashboardLatitude = $storedCoordinates['active_location_latitude']
        ?? $storedCoordinates['location_latitude']
        ?? $dashboardLatitude;
    $dashboardLongitude = $storedCoordinates['active_location_longitude']
        ?? $storedCoordinates['location_longitude']
        ?? $dashboardLongitude;
    $locationName = $storedCoordinates['active_location_name']
        ?? $storedCoordinates['location_name']
        ?? $locationName;
    $dashboardTimezone = gaugeIqDashboardSetting($pdo, 'location_timezone')
        ?? $storedCoordinates['active_location_timezone']
        ?? $dashboardTimezone;
    try { new DateTimeZone($dashboardTimezone); } catch (Throwable) { $dashboardTimezone = (string)($config['app']['timezone'] ?? 'UTC'); }
}
$dashboardLatitudeFloat = is_numeric($dashboardLatitude) ? (float)$dashboardLatitude : 0.0;
$dashboardLongitudeFloat = is_numeric($dashboardLongitude) ? (float)$dashboardLongitude : 0.0;
$dashboardTimezone = 'Africa/Johannesburg';
date_default_timezone_set($dashboardTimezone);
$activeLocationChangedAt = '';

try {
    $changedAtKey = $locationId === 2 ? 'second_location_changed_at' : 'active_location_changed_at';
    $changedAtStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $changedAtStmt->execute([$changedAtKey]);
    $changedAtValue = $changedAtStmt->fetchColumn();
    $activeLocationChangedAt = is_string($changedAtValue) ? $changedAtValue : '';
    $latestSql = "SELECT * FROM gaugeiq_pressure_readings
                  WHERE location_id = ? AND (source IS NULL OR source = 'Open-Meteo')";
    $latestParams = [$locationId];
    if ($activeLocationChangedAt !== '') {
        $latestSql .= ' AND created_at >= ?';
        $latestParams[] = $activeLocationChangedAt;
    }
    $latestSql .= ' ORDER BY id DESC LIMIT 1';
    $latestStmt = $pdo->prepare($latestSql);
    $latestStmt->execute($latestParams);
    $latest = $latestStmt->fetch() ?: null;

    // Use recorded pressure extrema from the latest 30 days, anchored to the
    // newest observation and scoped to the active location.
    $pressureRangeEnd = $latest && !empty($latest['observed_at'])
        ? strtotime((string)$latest['observed_at'])
        : time();
    if ($pressureRangeEnd === false) {
        $pressureRangeEnd = time();
    }
    $pressureRangeStartText = date('Y-m-d\\TH:i:s', $pressureRangeEnd - (30 * 86400));
    $pressureRangeEndText = date('Y-m-d\\TH:i:s', $pressureRangeEnd);
    $pressureRangeSql = "SELECT MIN(pressure_hpa) AS pressure_low, MAX(pressure_hpa) AS pressure_high
                         FROM gaugeiq_pressure_readings
                         WHERE location_id = ? AND observed_at >= ? AND observed_at <= ?
                           AND (source IS NULL OR source IN ('Open-Meteo', 'Open-Meteo Historical Weather'))";
    $pressureRangeParams = [$locationId, $pressureRangeStartText, $pressureRangeEndText];
    if ($activeLocationChangedAt !== '') {
        $pressureRangeSql .= ' AND created_at >= ?';
        $pressureRangeParams[] = $activeLocationChangedAt;
    }
    $pressureRangeStmt = $pdo->prepare($pressureRangeSql);
    $pressureRangeStmt->execute($pressureRangeParams);
    $pressureHistory = $pressureRangeStmt->fetch() ?: [];

    // Dashboard rendering is read-only: display the latest stored reading.
    // New observations are collected by the scheduled server-side monitor, not on app open.

    $current = $latest;
    if ($current) {
        $decodedForecast = json_decode((string)($current['forecast_json'] ?? '[]'), true);
        $current['forecast'] = is_array($decodedForecast) ? $decodedForecast : [];
    }
    // Show the pressure change over approximately one hour, using only
    // readings stored by the hourly Open-Meteo cron. The ±30-minute window
    // accommodates the hourly collection cadence without fetching on open.
    $change = 0.0;
    if ($latest && !empty($latest['observed_at'])) {
        $latestTimestamp = strtotime((string)$latest['observed_at']);
        if ($latestTimestamp !== false) {
            $targetTimestamp = $latestTimestamp - 3600;
            $windowStart = date('Y-m-d\\TH:i:s', $targetTimestamp - 1800);
            $windowEnd = date('Y-m-d\\TH:i:s', $targetTimestamp + 1800);
            $pressurePriorSql = "SELECT pressure_hpa, observed_at
                                 FROM gaugeiq_pressure_readings
                                 WHERE location_id = ? AND observed_at >= ? AND observed_at <= ?
                                   AND (source IS NULL OR source = 'Open-Meteo')";
            $pressurePriorParams = [$locationId, $windowStart, $windowEnd];
            if ($activeLocationChangedAt !== '') {
                $pressurePriorSql .= ' AND created_at >= ?';
                $pressurePriorParams[] = $activeLocationChangedAt;
            }
            $pressurePriorSql .= ' ORDER BY observed_at ASC, id ASC';
            $pressurePriorStmt = $pdo->prepare($pressurePriorSql);
            $pressurePriorStmt->execute($pressurePriorParams);
            $pressurePriorRows = $pressurePriorStmt->fetchAll();
            $closestPressurePrior = null;
            $closestPressureDistance = PHP_INT_MAX;
            foreach ($pressurePriorRows as $pressurePriorRow) {
                $pressurePriorTimestamp = strtotime((string)($pressurePriorRow['observed_at'] ?? ''));
                if ($pressurePriorTimestamp === false) {
                    continue;
                }
                $distance = abs($pressurePriorTimestamp - $targetTimestamp);
                if ($distance < $closestPressureDistance) {
                    $closestPressureDistance = $distance;
                    $closestPressurePrior = $pressurePriorRow;
                }
            }
            if ($closestPressurePrior !== null) {
                $change = (float)$latest['pressure_hpa'] - (float)$closestPressurePrior['pressure_hpa'];
            }
        }
    }

    $settings = [];
    $monitorSuccessKey = 'monitor_last_success_at' . $locationStatusSuffix;
    $monitorErrorKey = 'monitor_last_error' . $locationStatusSuffix;
    $lastMonitorAt = gaugeIqDashboardSetting($pdo, $monitorSuccessKey);
    $monitorError = gaugeIqDashboardSetting($pdo, $monitorErrorKey);
    $subscriptionCount = (int)$pdo->query('SELECT COUNT(*) FROM gaugeiq_push_subscriptions')->fetchColumn();
    $enabledRuleStmt = $pdo->prepare('SELECT COUNT(*) FROM gaugeiq_alert_rules WHERE location_id = ? AND enabled = 1');
    $enabledRuleStmt->execute([$locationId]);
    $enabledRuleCount = (int)$enabledRuleStmt->fetchColumn();
    $stabilityThresholdStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $stabilityThresholdStmt->execute(['stability_alert_threshold' . $locationStatusSuffix]);
    $stabilityThresholdValue = $stabilityThresholdStmt->fetchColumn();
    $weatherStabilityAlertThreshold = ($stabilityThresholdValue !== false && is_numeric($stabilityThresholdValue)
        && (float)$stabilityThresholdValue >= 0 && (float)$stabilityThresholdValue <= 10)
        ? 10.0 - (float)$stabilityThresholdValue
        : null;
} catch (Throwable $e) {
    $current = null;
    $latest = null;
    $change = 0.0;
    $error = $e->getMessage();
    $lastMonitorAt = null;
    $monitorError = '';
    $subscriptionCount = 0;
    $enabledRuleCount = 0;
}

$checkMinutes = max(1, (int)$config['pressure']['check_interval_minutes']);
// The cPanel background monitor is scheduled hourly.
$monitorCronMinutes = 60;
$nextMonitorAt = $lastMonitorAt ? strtotime($lastMonitorAt) + ($monitorCronMinutes * 60) : null;
$monitorAge = $lastMonitorAt ? time() - (int)strtotime($lastMonitorAt) : null;
$monitorHealthy = $monitorAge !== null && $monitorAge <= ($monitorCronMinutes * 60 * 1.5);
$cronScript = realpath(__DIR__ . '/../cron/check-pressure.php') ?: (__DIR__ . '/../cron/check-pressure.php');
$cronCommand = '/usr/local/bin/php -q ' . escapeshellarg($cronScript);

$weatherMapJsVersion = (string) (filemtime(__DIR__ . '/js/weather-map.js') ?: time());

// Read the cron-generated Moon & Tide snapshot for inclusion in the initial
// dashboard response. The dashboard never refreshes this data; cron owns it.
$moonTideSnapshot = null;
try {
    $snapshotStmt = $pdo->prepare('SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1');
    $snapshotStmt->execute(['moon_tide_snapshot_location_' . $locationId]);
    $snapshotRaw = $snapshotStmt->fetchColumn();
    if (is_string($snapshotRaw) && $snapshotRaw !== '') {
        $decodedSnapshot = json_decode($snapshotRaw, true);
        if (is_array($decodedSnapshot)
            && !empty($decodedSnapshot['generatedAt'])
            && isset($decodedSnapshot['astronomy'], $decodedSnapshot['tides'])) {
            $moonTideSnapshot = $decodedSnapshot;
        }
    }
} catch (Throwable $snapshotReadError) {
    error_log('GaugeIQ dashboard Moon & Tide snapshot read failed: ' . $snapshotReadError->getMessage());
}
$moonTideSnapshotJson = json_encode(
    $moonTideSnapshot,
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
) ?: 'null';
$moonSnapshotPayloadBytes = $moonTideSnapshot && isset($moonTideSnapshot['astronomy'])
    ? strlen((string)json_encode(['astronomy' => $moonTideSnapshot['astronomy']], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES))
    : 0;
$tideSnapshotPayloadBytes = $moonTideSnapshot
    ? strlen((string)json_encode([
        'tides' => $moonTideSnapshot['tides'] ?? null,
        'marine' => $moonTideSnapshot['marine'] ?? null,
        'seaTemperature' => $moonTideSnapshot['seaTemperature'] ?? null,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES))
    : 0;

$lastRefreshedLabel = 'Last updated — waiting for the first scheduled server check';
if ($current && !empty($current['observed_at'])) {
    $lastRefreshedTimestamp = strtotime((string)$current['observed_at']);
    if ($lastRefreshedTimestamp !== false) {
        $lastRefreshedLabel = 'Last updated at ' . date('d M Y, H:i', $lastRefreshedTimestamp);
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#f3f4f6" id="themeColorMeta">
<link rel="manifest" href="manifest.json">
<link rel="icon" type="image/png" sizes="192x192" href="/branding/icon-192.png">
<link rel="apple-touch-icon" href="/branding/apple-touch-icon.png">
<link rel="preconnect" href="https://unpkg.com" crossorigin>
<link rel="preconnect" href="https://tiles.openfreemap.org">
<link rel="preconnect" href="https://openmeteo.s3.amazonaws.com">
<link rel="modulepreload" href="https://unpkg.com/maplibre-gl@6.10.0/dist/maplibre-gl.mjs" crossorigin>
<link rel="modulepreload" href="https://unpkg.com/@openmeteo/weather-map-layer@0.3.1/dist/index.mjs" crossorigin>
<link rel="modulepreload" href="js/weather-map.js?v=20261219-lightning-health-independent'UTF-8') ?>" crossorigin>
<link rel="stylesheet" href="css/app.css?v=20261218-wvi-container-fill">
<link rel="stylesheet" href="css/admin-interactions.css?v=20261116-hud-feedback">
<link rel="stylesheet" href="css/wave-buoy.css?v=20261210-interactive">
<link rel="stylesheet" href="https://unpkg.com/maplibre-gl@6.10.0/dist/maplibre-gl.css">
<script type="module" src="js/weather-map.js?v=<?= htmlspecialchars($weatherMapJsVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
<script type="module" src="js/wind-anemometer.js?v=20261213-rotor-042"></script>
<script defer src="js/weather-map-prefetch-summary.js?v=20261216-phone-download-meter"></script>
<title>GaugeIQ</title>
</head>
<body data-weather-formulas="<?= htmlspecialchars((string)$weatherFormulaJson, ENT_QUOTES, 'UTF-8') ?>" data-monitor-last-success-at="<?= htmlspecialchars((string)($lastMonitorAt ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-location-id="<?= $locationId ?>">
<script type="application/json" id="moonTideSnapshotData" data-moon-payload-bytes="<?= (int)$moonSnapshotPayloadBytes ?>" data-tide-payload-bytes="<?= (int)$tideSnapshotPayloadBytes ?>"><?= $moonTideSnapshotJson ?></script>
<div id="gaugeiqLoadingScreen" class="gaugeiq-loading-screen" role="status" aria-live="polite" aria-label="Loading GaugeIQ">
    <img src="/branding/gaugeiq-logo-dark-background-original.png" alt="GaugeIQ" width="300" height="120" fetchpriority="high">
    <p id="gaugeiqLoadingMessage">Loading your weather dashboard…</p>
    <span class="gaugeiq-loading-indicator" aria-hidden="true"></span>
</div>
<main class="shell">
    <div id="updateNotice" class="update-notice" hidden role="status">
        <strong id="updateNoticeTitle">GaugeIQ Update Available</strong>
        <span id="updateNoticeText"></span>
        <div class="update-notice-actions">
            <a class="update-notice-primary" href="admin.php">Update Now</a>
            <a id="updateNoticeLink" class="update-notice-secondary" href="#" target="_blank" rel="noopener">View Changes</a>
        </div>
    </div>

    <header class="dashboard-header">
        <div class="header-brand">
            <img src="/branding/gaugeiq-logo-dark-background-original.png" alt="GaugeIQ" width="150" height="60" class="header-brand-logo">
        </div>
        <div class="header-actions">
            <button id="gaugeiqMenuButton" class="menu-button" type="button" aria-label="Open GaugeIQ administration">Admin</button>
        </div>
    </header>
    <?php if ($secondLocationEnabled): ?>
    <nav class="location-switcher" aria-label="Monitoring location">
        <a class="secondary button-link<?= $locationId === 1 ? ' active' : '' ?>" href="?location=1" <?= $locationId === 1 ? 'aria-current="page"' : '' ?>><?= htmlspecialchars((string)($storedCoordinates['location_name'] ?? $config['pressure']['location_name'] ?? 'Location 1'), ENT_QUOTES, 'UTF-8') ?></a>
        <a class="secondary button-link<?= $locationId === 2 ? ' active' : '' ?>" href="?location=2" <?= $locationId === 2 ? 'aria-current="page"' : '' ?>><?= htmlspecialchars((string)($storedCoordinates['second_location_name'] ?? 'Location 2'), ENT_QUOTES, 'UTF-8') ?></a>
    </nav>
    <?php endif; ?>

    <?php
    $temperatureC = $current ? (float)($current['temperature_c'] ?? 0.0) : 0.0;
    $dewPointC = $current ? (float)($current['dew_point_c'] ?? 0.0) : 0.0;
    $feelsLikeC = $current && isset($current['feels_like_c']) ? (float)$current['feels_like_c'] : $temperatureC;
    $forecast = $current && is_array($current['forecast'] ?? null) ? $current['forecast'] : [];
    // Daily highs/lows are stored inside forecast_json, not as columns on the
    // current-reading row. Read the first normalised forecast day for today's card.
    $forecastHighValue = $forecast[0]['temperature_max_c'] ?? ($current['forecast_high_c'] ?? null);
    $forecastLowValue = $forecast[0]['temperature_min_c'] ?? ($current['forecast_low_c'] ?? null);
    $forecastHighC = is_numeric($forecastHighValue) ? (float)$forecastHighValue : null;
    $forecastLowC = is_numeric($forecastLowValue) ? (float)$forecastLowValue : null;
    $humidityPercent = $current ? max(0.0, min(100.0, (float)$current['humidity_percent'])) : 0.0;
    $humidityZone = !$current ? 'Unavailable' : ($humidityPercent < 40 ? 'Dry' : ($humidityPercent < 60 ? 'Comfortable' : 'Humid'));
    $humidityZoneClass = !$current ? 'unavailable' : ($humidityPercent >= 75 ? 'humid-high' : strtolower(str_replace(' ', '-', $humidityZone)));
    $rainfallMm = $current ? max(0.0, (float)($current['rainfall_mm'] ?? 0.0)) : 0.0;
    // Sum one stored Open-Meteo rainfall sample per hour over the latest 24 hours.
    // The hourly monitor stores one sample per hour; keep the latest sample
    // within each hour to avoid double-counting the same hourly period.
    $rainfall24hMm = 0.0;
    try {
        if ($current && !empty($current['observed_at'])) {
            $currentRainTimestamp = strtotime((string)$current['observed_at']);
            if ($currentRainTimestamp !== false) {
                $rainfallWindowStart = date('Y-m-d\\TH:i:s', $currentRainTimestamp - 86400);
                $rainfallWindowEnd = date('Y-m-d\\TH:i:s', $currentRainTimestamp);
                $rainfall24hStmt = $pdo->prepare(
                    "SELECT rainfall_mm, observed_at
                     FROM gaugeiq_pressure_readings
                     WHERE location_id = ? AND observed_at > ? AND observed_at <= ?
                       AND (source IS NULL OR source = 'Open-Meteo')" .
                       ($activeLocationChangedAt !== '' ? " AND created_at >= ?" : "") .
                     " ORDER BY observed_at ASC, id ASC"
                );
                $rainfallParams = [$locationId, $rainfallWindowStart, $rainfallWindowEnd];
                if ($activeLocationChangedAt !== '') $rainfallParams[] = $activeLocationChangedAt;
                $rainfall24hStmt->execute($rainfallParams);
                $hourlyRainfall = [];
                foreach ($rainfall24hStmt->fetchAll() as $rainfallRow) {
                    $rainTimestamp = strtotime((string)($rainfallRow['observed_at'] ?? ''));
                    if ($rainTimestamp === false || !is_numeric($rainfallRow['rainfall_mm'] ?? null)) {
                        continue;
                    }
                    $hourKey = date('Y-m-d H', $rainTimestamp);
                    // Ordered ascending, so later samples replace earlier samples in the hour.
                    $hourlyRainfall[$hourKey] = max(0.0, (float)$rainfallRow['rainfall_mm']);
                }
                $rainfall24hMm = array_sum($hourlyRainfall);
            }
        }
    } catch (Throwable $e) {
        // Keep the dashboard available if the optional rolling rainfall query fails.
        $rainfall24hMm = $rainfallMm;
    }
    $cloudCoverPercent = $current ? max(0.0, min(100.0, (float)($current['cloud_cover_percent'] ?? 0.0))) : 0.0;
    $pressureLow = isset($pressureHistory['pressure_low']) ? (float)$pressureHistory['pressure_low'] : ($current ? (float)$current['pressure_hpa'] : 0.0);
    $pressureHigh = isset($pressureHistory['pressure_high']) ? (float)$pressureHistory['pressure_high'] : ($current ? (float)$current['pressure_hpa'] : 0.0);
    $pressureRange = max(0.1, $pressureHigh - $pressureLow);
    $pressureRatio = $current ? max(0.0, min(1.0, ((float)$current['pressure_hpa'] - $pressureLow) / $pressureRange)) : 0.0;
    // Resolve today's forecast by date in GaugeIQ's configured local timezone.
    // Don't blindly use index 0: older stored forecasts can start on a different day.
    $todayDate = (new DateTimeImmutable('now', new DateTimeZone($dashboardTimezone)))->format('Y-m-d');
    $todayForecast = null;
    foreach ($forecast as $forecastDay) {
        if (!is_array($forecastDay)) {
            continue;
        }
        $forecastDate = (string)($forecastDay['date'] ?? '');
        if ($forecastDate === $todayDate) {
            $todayForecast = $forecastDay;
            break;
        }
        if ($todayForecast === null && $forecastDate !== '' && $forecastDate > $todayDate) {
            $todayForecast = $forecastDay;
        }
    }
    $rainForecastValue = null;
    if (is_array($todayForecast)) {
        // Prefer rain-only daily totals; the precipitation total can also include snow.
        if (isset($todayForecast['rain_only_mm']) && is_numeric($todayForecast['rain_only_mm'])) {
            $rainForecastValue = (float)$todayForecast['rain_only_mm'];
        } elseif (isset($todayForecast['rain_mm']) && is_numeric($todayForecast['rain_mm'])) {
            // Backward compatibility for stored forecasts created before rain_only_mm existed.
            $rainForecastValue = (float)$todayForecast['rain_mm'];
        }
    }
    $rainForecastAvailable = $rainForecastValue !== null;
    $rainForecastMm = $rainForecastAvailable ? max(0.0, $rainForecastValue) : 0.0;
    $rainForecastRatioPercent = $rainForecastAvailable ? max(0.0, min(100.0, ($rainForecastMm / 10.0) * 100.0)) : 0.0;
    $rainProbabilityPercent = is_array($todayForecast) && isset($todayForecast['rain_probability_percent']) && is_numeric($todayForecast['rain_probability_percent'])
        ? max(0, min(100, (int)$todayForecast['rain_probability_percent']))
        : null;
    // Open-Meteo's current rain field is the latest current-period observation,
    // not the same thing as the forecast daily accumulation.
    $observedRainfallMm = $current && is_numeric($current['rainfall_mm'] ?? null)
        ? max(0.0, (float)$current['rainfall_mm'])
        : null;

    $rainfallNowcast = null;
    $nowcastIsStale = true;
    try {
        $nowcastStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
        $nowcastStmt->execute([$locationId === 2 ? 'weather_map_rainfall_nowcast_location_2' : 'weather_map_rainfall_nowcast']);
        $nowcastJson = $nowcastStmt->fetchColumn();
        if (is_string($nowcastJson) && $nowcastJson !== '') {
            $decodedNowcast = json_decode($nowcastJson, true);
            $updatedTimestamp = is_array($decodedNowcast) ? strtotime((string)($decodedNowcast['updated_at'] ?? '')) : false;

            if (is_array($decodedNowcast) && $updatedTimestamp !== false &&
                $updatedTimestamp >= time() - 3 * 3600 && $updatedTimestamp <= time() + 900) {
                // Use only fresh model data for plotted echoes and rainfall amounts.
                $rainfallNowcast = $decodedNowcast;
                $nowcastIsStale = false;
            }
        }
    } catch (Throwable $nowcastReadError) {
        // Keep the radar panel visible even when its scheduled payload cannot be read.
    }
    if (!is_array($rainfallNowcast)) {
        $rainfallNowcast = [
            'status' => 'waiting', 'frames' => [], 'updated_at' => null,
            'schema_version' => 2, 'rain_footprint_trend' => 'not_assessed',
            'forecast_consistency' => 'no_signal',
        ];
    }
    // Preserve the independent ECMWF forecast before constructing the two-source assessment.
    $ecmwfRainfallNowcast = $rainfallNowcast;
    $ecmwfNowcastIsStale = $nowcastIsStale;
    $h60bObservedNowcast = [
        'source' => 'EUMETSAT H-SAF H60B observed precipitation',
        'status' => 'waiting', 'frames' => [], 'updated_at' => null,
        'schema_version' => 3, 'rain_footprint_trend' => 'not_assessed',
        'forecast_consistency' => 'observed',
    ];

    // H60B observations, ECMWF forecasts and GaugeIQ projections remain separate source payloads.
    $h60bRadarActive = false;
    $eumetsatSourceOnline = false;
    $eumetsatObservationHealth = ['status' => 'offline', 'age_seconds' => null];
    $h60bRadarMotion = [];
    try {
        $h60bKey = $locationId === 2 ? 'h60b_rain_intelligence_location_2' : 'h60b_rain_intelligence';
        $h60bStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
        $h60bStmt->execute([$h60bKey]);
        $h60bRaw = $h60bStmt->fetchColumn();
        $h60bSnapshot = is_string($h60bRaw) && $h60bRaw !== '' ? json_decode($h60bRaw, true) : null;
        // Match the public Rain Intelligence API: native NetCDF snapshots are
        // fresh according to the observation valid_at timestamp, not the
        // database write time. This prevents a ready API being shown OFFLINE
        // when its native observation is current but updated_at is older.
        $h60bFreshnessValue = is_array($h60bSnapshot) &&
            ($h60bSnapshot['numeric_rainfall_available'] ?? false) === true
                ? (string)($h60bSnapshot['native_observation']['valid_at'] ?? '')
                : (string)($h60bSnapshot['updated_at'] ?? '');
        $h60bUpdated = strtotime($h60bFreshnessValue);
        $hasNativeH60B = is_array($h60bSnapshot) &&
            str_starts_with((string)($h60bSnapshot['source'] ?? ''), 'EUMETSAT H-SAF H60B') &&
            $h60bUpdated !== false &&
            ($h60bSnapshot['numeric_rainfall_available'] ?? false) === true &&
            ($h60bSnapshot['measurement_source'] ?? '') === 'native_netcdf';
        if ($hasNativeH60B) {
            $eumetsatObservationHealth = H60BRainIntelligence::observationHealth($h60bFreshnessValue);
        }
        $eumetsatSourceOnline = $hasNativeH60B && $eumetsatObservationHealth['status'] === 'online';
        $h60bSnapshotUsable = $hasNativeH60B && $eumetsatObservationHealth['status'] !== 'offline';
        if ($h60bSnapshotUsable && is_array($h60bSnapshot['frames'] ?? null)) {
            $observedFrames = array_values(array_filter($h60bSnapshot['frames'], 'is_array'));
            usort($observedFrames, static fn(array $a, array $b): int =>
                (strtotime((string)($b['time'] ?? '')) ?: 0) <=> (strtotime((string)($a['time'] ?? '')) ?: 0)
            );
            $h60bRadarFrames = [];
            foreach ($observedFrames as $observedFrame) {
                $footprint = is_array($observedFrame['footprint'] ?? null) ? $observedFrame['footprint'] : null;
                $distance = is_array($footprint) && is_numeric($footprint['nearest_distance_km'] ?? null)
                    ? (float)$footprint['nearest_distance_km'] : null;
                $intensity = is_array($footprint) ? (string)($footprint['dominant_intensity'] ?? '') : '';
                $centroidLatitude = is_array($footprint) && is_numeric($footprint['centroid_latitude'] ?? null)
                    ? (float)$footprint['centroid_latitude'] : null;
                $centroidLongitude = is_array($footprint) && is_numeric($footprint['centroid_longitude'] ?? null)
                    ? (float)$footprint['centroid_longitude'] : null;
                $clusterDistance = $centroidLatitude !== null && $centroidLongitude !== null
                    ? H60BRainIntelligence::distanceKm($dashboardLatitudeFloat, $dashboardLongitudeFloat, $centroidLatitude, $centroidLongitude)
                    : null;
                // Native H60B snapshots publish the nearest wet pixel and its
                // coordinates, not a precomputed bearing. Derive the bearing
                // from those coordinates so a valid native footprint is not
                // silently discarded by the dashboard.
                $clusterBearing = $centroidLatitude !== null && $centroidLongitude !== null
                    ? H60BRainIntelligence::bearingDegrees($dashboardLatitudeFloat, $dashboardLongitudeFloat, $centroidLatitude, $centroidLongitude)
                    : null;
                $bearing = is_array($footprint) && is_numeric($footprint['nearest_bearing_degrees'] ?? null)
                    ? (float)$footprint['nearest_bearing_degrees']
                    : $clusterBearing;
                $hasFootprint = $distance !== null && $bearing !== null && $clusterDistance !== null &&
                    $clusterBearing !== null &&
                    in_array($intensity, ['light', 'moderate', 'heavy', 'very_heavy', 'extreme'], true);
                $radarPixels = is_array($footprint['radar_pixels'] ?? null)
                    ? $footprint['radar_pixels']
                    : [];
                $radarCells = [];
                foreach ($radarPixels as $pixel) {
                    if (!is_array($pixel) ||
                        !is_numeric($pixel['latitude'] ?? null) ||
                        !is_numeric($pixel['longitude'] ?? null) ||
                        !is_numeric($pixel['distance_km'] ?? null) ||
                        (float)$pixel['distance_km'] > 50.0) {
                        continue;
                    }
                    $pixelIntensity = (string)($pixel['intensity'] ?? '');
                    if (!in_array($pixelIntensity, ['light', 'moderate', 'heavy', 'very_heavy', 'extreme'], true)) {
                        continue;
                    }
                    $radarCells[] = [
                        'latitude' => (float)$pixel['latitude'],
                        'longitude' => (float)$pixel['longitude'],
                        'distance_km' => round((float)$pixel['distance_km'], 2),
                        'bearing_degrees' => round(H60BRainIntelligence::bearingDegrees(
                            $dashboardLatitudeFloat,
                            $dashboardLongitudeFloat,
                            (float)$pixel['latitude'],
                            (float)$pixel['longitude']
                        ), 2),
                        'intensity' => $pixelIntensity,
                        'rainfall_mm_per_hour' => (float)($pixel['rainfall_mm_per_hour'] ?? 0.0),
                        'quality_index_percent' => (float)($pixel['quality_index_percent'] ?? 0.0),
                    ];
                }
                $nearestWithinRadar = $hasFootprint && $distance <= 50.0;
                $h60bRadarFrames[] = [
                    'time' => (string)($observedFrame['time'] ?? ''),
                    'nearest_rain_km' => $nearestWithinRadar ? round($distance, 1) : null,
                    'nearest_wet_distance_km' => $hasFootprint ? round($distance, 1) : null,
                    'nearest_wet_intensity' => $hasFootprint ? (string)$footprint['nearest_intensity'] : null,
                    'wet_pixels_within_600km' => (int)($observedFrame['wet_pixels_within_radius'] ?? ($footprint['pixel_count'] ?? 0)),
                    'nearest_rain_bearing_degrees' => $nearestWithinRadar ? round($bearing, 1) : null,
                    'nearest_rain_intensity' => $nearestWithinRadar ? (string)$footprint['nearest_intensity'] : null,
                    'rain_cells' => $radarCells,
                ];
            }
            // Native H60B history is stored oldest-to-newest for motion analysis.
            // The dashboard scan selector, however, must present the newest sample first.
            usort($h60bRadarFrames, static fn(array $a, array $b): int =>
                (strtotime((string)($b['time'] ?? '')) ?: 0) <=>
                (strtotime((string)($a['time'] ?? '')) ?: 0)
            );
            if ($h60bRadarFrames !== []) {
                $h60bRadarActive = true;
                $h60bRadarMotion = is_array($h60bSnapshot['motion'] ?? null) ? $h60bSnapshot['motion'] : [];
                $motionStatus = (string)($h60bRadarMotion['status'] ?? '');
                $closingSpeed = is_numeric($h60bRadarMotion['closing_speed_kmh'] ?? null) ? (float)$h60bRadarMotion['closing_speed_kmh'] : null;
                $motionConfidence = (string)($h60bRadarMotion['confidence'] ?? 'low');
                $motionObservations = (int)($h60bRadarMotion['observations'] ?? 0);
                $reliableMotion = in_array($motionConfidence, ['medium', 'high'], true) && $motionObservations >= 3;
                $rainTrend = $motionStatus === 'no_current_wet_footprint'
                    ? 'not_assessed'
                    : ($reliableMotion && ($motionStatus === 'approaching' || ($closingSpeed !== null && $closingSpeed >= 5.0))
                        ? 'closing'
                        : ($reliableMotion && $closingSpeed !== null && $closingSpeed <= -5.0
                            ? 'receding'
                            : ($motionStatus === 'movement_detected' ? 'steady' : 'not_assessed')));
                $h60bObservedNowcast = [
                    'source' => 'EUMETSAT H-SAF H60B observed precipitation',
                    'status' => 'observed', 'schema_version' => 3,
                    'updated_at' => (string)$h60bSnapshot['updated_at'],
                    'frames' => $h60bRadarFrames,
                    'current_frame' => $h60bRadarFrames[0],
                    'rain_footprint_trend' => $rainTrend,
                    'forecast_consistency' => 'observed',
                ];
            }
        }
    } catch (Throwable $h60bRadarReadError) {
        // Keep the radar shell available; never fall back to presenting model data as live radar.
    }
    if (!$h60bRadarActive) {
        $h60bObservedNowcast['status'] = 'waiting';
        $h60bObservedNowcast['frames'] = [];
        $h60bObservedNowcast['updated_at'] = null;
    }

    // Build three distinct forecast views from the cached source data. Recorded rainfall
    // is deliberately not consulted: only projected H60B and ECMWF forecast cells agree.
    $rainfallPredictions = RainfallPredictionService::build(
        $ecmwfNowcastIsStale ? [] : $ecmwfRainfallNowcast,
        $h60bObservedNowcast['frames'],
        $h60bRadarMotion,
        $dashboardLatitudeFloat,
        $dashboardLongitudeFloat
    );
    $ecmwfRainfallNowcast = $rainfallPredictions['ecmwf'];
    $h60bModelNowcast = $rainfallPredictions['h60b_model'];
    $rainfallNowcast = $rainfallPredictions['combined'];
    // The primary Rain Radar is an observation display: prefer the current
    // native H60B scan that also drives the Satellite View precipitation layer.
    // ECMWF remains a separate forecast/agreement signal and is not substituted
    // for observed rainfall. Fall back to the combined forecast only when H60B
    // has no usable native observation.
    if (($h60bObservedNowcast['status'] ?? '') === 'observed' &&
        is_array($h60bObservedNowcast['frames'] ?? null) &&
        $h60bObservedNowcast['frames'] !== []) {
        $rainfallNowcast = $h60bObservedNowcast;
        $nowcastIsStale = false;
        $h60bRadarActive = true;
    } else {
        $rainfallNowcast = $rainfallPredictions['combined'];
        $nowcastIsStale = $ecmwfNowcastIsStale;
        $h60bRadarActive = false;
    }

    // Top-card feed indicators are based on source publication/observation health,
    // not on whether rain or clouds happen to be present at the selected location.
    $radarFeedHealthy = $eumetsatSourceOnline;
    $radarFeedStatusLabel = strtoupper((string)$eumetsatObservationHealth['status']);
    $satelliteFeedHealthy = false;
    $satelliteFeedTitle = 'Satellite imagery feed unavailable or stale';
    try {
        $satelliteStatusPath = dirname(__DIR__) . '/storage/eumetsat-prefetch-status.json';
        $satellitePrefetchState = is_file($satelliteStatusPath)
            ? json_decode((string)file_get_contents($satelliteStatusPath), true)
            : null;
        $satelliteFinishedAt = is_array($satellitePrefetchState)
            ? strtotime((string)($satellitePrefetchState['finished_at'] ?? ''))
            : false;
        $satelliteDiagnostics = is_array($satellitePrefetchState['diagnostics'] ?? null)
            ? $satellitePrefetchState['diagnostics']
            : [];
        $satelliteCommonAge = $satelliteDiagnostics['latestCommonAgeMinutes'] ?? null;
        $satelliteFeedHealthy = is_array($satellitePrefetchState) &&
            ($satellitePrefetchState['status'] ?? '') === 'complete' &&
            $satelliteFinishedAt !== false &&
            $satelliteFinishedAt >= time() - 2 * 3600 &&
            $satelliteFinishedAt <= time() + 900 &&
            is_numeric($satelliteCommonAge) &&
            (float)$satelliteCommonAge >= 0 &&
            (float)$satelliteCommonAge <= 120;
        if ($satelliteFeedHealthy) {
            $satelliteFeedTitle = 'Satellite imagery feed healthy; latest common observation ' .
                number_format((float)$satelliteCommonAge, 0) . ' minutes old';
        } elseif (is_array($satellitePrefetchState) && ($satellitePrefetchState['status'] ?? '') === 'failed') {
            $satelliteFeedTitle = 'Satellite imagery prefetch failed';
        }
    } catch (Throwable $satelliteStatusError) {
        // Keep the top card available if the optional imagery status file is unreadable.
    }

    $forecastCondition = static function (?int $code, bool $isDay = true): array {
        $clearIcon = $isDay ? 'clear-day' : 'clear-night';
        $mostlyClearIcon = $isDay ? 'clear-day' : 'clear-night';
        $partlyCloudyIcon = $isDay ? 'partly-cloudy-day' : 'partly-cloudy-night';
        return match (true) {
            $code === null => ['icon' => '—', 'slug' => null, 'label' => 'Unavailable'],
            $code === 0 => ['icon' => '☀️', 'slug' => $clearIcon, 'label' => 'Clear sky'],
            $code === 1 => ['icon' => '🌤️', 'slug' => $mostlyClearIcon, 'label' => 'Mainly clear'],
            $code === 2 => ['icon' => '⛅', 'slug' => $partlyCloudyIcon, 'label' => 'Partly cloudy'],
            $code === 3 => ['icon' => '☁️', 'slug' => 'overcast', 'label' => 'Overcast'],
            in_array($code, [45, 48], true) => ['icon' => '🌫️', 'slug' => 'fog', 'label' => 'Fog'],
            in_array($code, [51, 53, 55], true) => ['icon' => '🌦️', 'slug' => 'rain', 'label' => 'Drizzle'],
            in_array($code, [56, 57, 66, 67], true) => ['icon' => '🌧️', 'slug' => 'rain', 'label' => 'Freezing precipitation'],
            in_array($code, [61, 63, 65, 80, 81, 82], true) => ['icon' => '🌧️', 'slug' => 'rain', 'label' => 'Rain'],
            in_array($code, [71, 73, 75, 77, 85, 86], true) => ['icon' => '🌨️', 'slug' => 'snow', 'label' => 'Snow'],
            in_array($code, [95, 96, 99], true) => ['icon' => '⛈️', 'slug' => 'thunderstorm', 'label' => 'Thunderstorm'],
            default => ['icon' => '🌤️', 'slug' => $partlyCloudyIcon, 'label' => 'Mixed conditions'],
        };
    };

    // Two separate circular environmental instruments. Keep their centres
    // deliberately apart so the dials and their labels share the same axis.
    $climateGaugePoint = static function (float $cx, float $cy, float $angle, float $radius): array {
        $radians = deg2rad($angle);
        return [$cx + cos($radians) * $radius, $cy + sin($radians) * $radius];
    };
    $tempRatio = $current ? max(0.0, min(1.0, $temperatureC / 40.0)) : 0.0;
    $dewRatio = $current ? max(0.0, min(1.0, $dewPointC / 25.0)) : 0.0;
    $humidityRatio = $current ? $humidityPercent / 100.0 : 0.0;

    $tempStart = 210.0; $tempSweep = 120.0;
    $dewStart = 115.0; $dewSweep = 310.0;
    $humidityStart = 115.0; $humiditySweep = 310.0;
    $dewAngle = $dewStart + $dewRatio * $dewSweep;
    $humidityAngle = $humidityStart + $humidityRatio * $humiditySweep;
        $dewCx = 25.0; $dewCy = 50.0; $smallR = 20.0;
    $humidityCx = 75.0; $humidityCy = 50.0;

    $climateNeedlePath = static function (float $cx, float $cy, float $angle, float $length): string {
        $radians = deg2rad($angle);
        $perpX = -sin($radians);
        $perpY = cos($radians);
        $tipX = $cx + cos($radians) * $length;
        $tipY = $cy + sin($radians) * $length;
        $midX = $cx + cos($radians) * ($length * 0.42);
        $midY = $cy + sin($radians) * ($length * 0.42);
        $baseX = $cx - cos($radians) * 1.4;
        $baseY = $cy - sin($radians) * 1.4;
        $fmt = static fn(array $p): string => implode(' ', array_map(static fn(float $v): string => number_format($v, 3, '.', ''), $p));
        return 'M ' . $fmt([$baseX + $perpX * 0.9, $baseY + $perpY * 0.9])
            . ' L ' . $fmt([$midX + $perpX * 0.28, $midY + $perpY * 0.28])
            . ' L ' . $fmt([$tipX + $perpX * 0.045, $tipY + $perpY * 0.045])
            . ' L ' . $fmt([$tipX - $perpX * 0.045, $tipY - $perpY * 0.045])
            . ' L ' . $fmt([$midX - $perpX * 0.28, $midY - $perpY * 0.28])
            . ' L ' . $fmt([$baseX - $perpX * 0.9, $baseY - $perpY * 0.9]) . ' Z';
    };

    $dewNeedlePath = $climateNeedlePath($dewCx, $dewCy, $dewAngle, $smallR - 2.5);
    $humidityNeedlePath = $climateNeedlePath($humidityCx, $humidityCy, $humidityAngle, $smallR - 2.5);
    ?> 


        <article class="card metric-card temperature-summary-card">
            <div class="temperature-card-heading">
                <h1 id="dashboardLocationName"><?= htmlspecialchars($locationName, ENT_QUOTES) ?></h1>
                <p id="lastRefreshedAt" class="muted last-refreshed-at" role="status"><?= htmlspecialchars($lastRefreshedLabel, ENT_QUOTES) ?></p>
            </div>
            <?php if ($current): ?>
                <div class="temperature-summary-main">
                    <div class="temperature-summary-current">
                        <strong><?= number_format($temperatureC, 1) ?>°C</strong>
                        <span class="temperature-feels-like-direct">Feels like <?= number_format($feelsLikeC, 1) ?>°C</span>
                    </div>
                    <div class="temperature-summary-forecast">
                        <?php
                        $nextHourIsDay = is_array($forecast[0] ?? null) && array_key_exists('next_hour_is_day', $forecast[0])
                            ? (bool)$forecast[0]['next_hour_is_day']
                            : true;
                        $nextHourCondition = $forecast
                            ? $forecastCondition(isset($forecast[0]['next_hour_weather_code']) && is_numeric($forecast[0]['next_hour_weather_code']) ? (int)$forecast[0]['next_hour_weather_code'] : null, $nextHourIsDay)
                            : ['icon' => '—', 'slug' => null, 'label' => 'Unavailable'];
                        ?>
                        <span class="temperature-forecast-icon" role="img" aria-label="<?= htmlspecialchars('Next hour: ' . $nextHourCondition['label'], ENT_QUOTES) ?>" title="<?= htmlspecialchars('Next hour: ' . $nextHourCondition['label'], ENT_QUOTES) ?>">
                            <?php if (is_string($nextHourCondition['slug'] ?? null)): ?>
                                <img src="/weather-icons/<?= htmlspecialchars($nextHourCondition['slug'], ENT_QUOTES) ?>.svg" alt="" aria-hidden="true" width="48" height="48">
                                <span class="temperature-forecast-fallback" aria-hidden="true" hidden><?= htmlspecialchars($nextHourCondition['icon'], ENT_QUOTES) ?></span>
                            <?php else: ?>
                                <?= htmlspecialchars($nextHourCondition['icon'], ENT_QUOTES) ?>
                            <?php endif; ?>
                        </span>
                        <div class="temperature-summary-forecast-details">
                            <div class="temperature-summary-range">
                                <div><span>High</span><strong><?= $forecastHighC !== null ? number_format((float)$forecastHighC, 1) . '°' : '—' ?></strong></div>
                                <div><span>Low</span><strong><?= $forecastLowC !== null ? number_format((float)$forecastLowC, 1) . '°' : '—' ?></strong></div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="temperature-stability-row temperature-comfort-alerts-row temperature-comfort-below" data-weather-stability-alert-threshold="<?= $weatherStabilityAlertThreshold !== null ? htmlspecialchars((string)$weatherStabilityAlertThreshold, ENT_QUOTES) : '' ?>">
                    <div class="top-status-indicators" aria-label="Scheduled updates, radar, satellite and compass location status">
                        <span class="top-status-indicator <?= $lastMonitorAt === null ? 'is-off' : ($monitorHealthy ? 'is-on' : 'is-error') ?>" role="img" aria-label="Scheduled data update <?= $lastMonitorAt === null ? 'status unavailable' : ($monitorHealthy ? 'running normally' : 'overdue or failing') ?>" title="Scheduled data update: <?= $lastMonitorAt === null ? 'no successful run recorded' : ($monitorHealthy ? 'last successful run ' . date('d M, H:i', (int)strtotime($lastMonitorAt)) : 'last successful run ' . date('d M, H:i', (int)strtotime($lastMonitorAt)) . ($monitorError !== '' ? ' · latest run reported an error' : ' · overdue')) ?>">
                            <svg class="top-status-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7v5h-5"/><path d="M4.9 19a9 9 0 0 0 14.2-2M4 17v-5h5"/><path d="M19.1 5A9 9 0 0 0 4.9 7"/></svg><span class="top-status-dash"></span>
                        </span>
                        <span class="top-status-indicator <?= $radarFeedHealthy ? 'is-on' : 'is-error' ?>" role="img" aria-label="Radar feed <?= htmlspecialchars(strtolower($radarFeedStatusLabel), ENT_QUOTES) ?>" title="Radar: <?= htmlspecialchars($radarFeedStatusLabel, ENT_QUOTES) ?><?= $eumetsatObservationHealth['age_seconds'] !== null ? ' · observation ' . (int)floor($eumetsatObservationHealth['age_seconds'] / 60) . ' minutes old' : ' · no valid native observation' ?>">
                            <svg class="top-status-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 12 20.5 7.5"/><path d="M12 12 4 7.5"/><path d="M12 12v9"/><path d="M3 12a9 9 0 0 1 18 0"/><path d="M6 12a6 6 0 0 1 12 0"/><circle cx="12" cy="12" r="1.5"/></svg><span class="top-status-dash"></span>
                        </span>
                        <span id="topSatelliteStatus" class="top-status-indicator <?= $satelliteFeedHealthy ? 'is-on' : 'is-error' ?>" role="img" aria-label="Satellite imagery feed <?= $satelliteFeedHealthy ? 'online' : 'offline' ?>" title="<?= htmlspecialchars($satelliteFeedTitle, ENT_QUOTES) ?>">
                            <svg class="top-status-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m12 2 3 3-3 3-3-3 3-3Z"/><path d="m5 9 3 3-3 3-3-3 3-3Z"/><path d="m19 9 3 3-3 3-3-3 3-3Z"/><path d="m12 16 3 3-3 3-3-3 3-3Z"/><path d="m8 12 4-4 4 4-4 4-4-4Z"/></svg><span class="top-status-dash"></span>
                        </span>
                    </div>
                    <div class="temperature-stability-label temperature-stability-inline" id="temperatureStabilityLabel"><strong id="temperatureStabilitySummary" class="temperature-stability-summary" aria-label="Weather Volatility Index score unavailable">—</strong></div>
                    <div class="temperature-conditions-inline" id="weatherConditions" aria-label="Conditions trend" role="img" aria-live="polite"><b class="conditions-status steady" aria-label="Steady">→</b></div>
                </div>
            <?php else: ?><div class="metric-unavailable">Unavailable</div><?php endif; ?>
            
        </article>

    <?php
    $forecastPreviewDays = [];
    $forecastTodayDate = (new DateTimeImmutable('now', new DateTimeZone($dashboardTimezone)))->format('Y-m-d');
    foreach ($forecast as $forecastDay) {
        if (!is_array($forecastDay) || !is_string($forecastDay['date'] ?? null) || $forecastDay['date'] <= $forecastTodayDate) {
            continue;
        }
        $forecastPreviewDays[] = $forecastDay;
        if (count($forecastPreviewDays) >= 3) {
            break;
        }
    }
    ?>



    <a class="card forecast-preview-card" href="forecast.php?location=<?= $locationId ?>" aria-label="Open the detailed seven-day weather forecast">
        <div class="section-heading forecast-preview-heading" style="text-align: left; justify-content: flex-start;">
            <div>
                <p class="label">A quick look at the days ahead</p>
            </div>
        </div>
        <div class="forecast-days forecast-preview-days">
            <?php foreach ($forecastPreviewDays as $forecastDay):
                $previewDate = new DateTimeImmutable((string)$forecastDay['date'], new DateTimeZone($dashboardTimezone));
                $previewCondition = $forecastCondition(
                    isset($forecastDay['weather_code']) && is_numeric($forecastDay['weather_code']) ? (int)$forecastDay['weather_code'] : null
                );
                $previewHigh = is_numeric($forecastDay['temperature_max_c'] ?? null) ? number_format((float)$forecastDay['temperature_max_c'], 0) . '°' : '—';
                $previewLow = is_numeric($forecastDay['temperature_min_c'] ?? null) ? number_format((float)$forecastDay['temperature_min_c'], 0) . '°' : '—';
                $previewRainChance = is_numeric($forecastDay['rain_probability_percent'] ?? null) ? (int)$forecastDay['rain_probability_percent'] . '%' : '—';
            ?>
                <div class="forecast-day">
                    <span class="forecast-day-name"><?= htmlspecialchars($previewDate->format('D'), ENT_QUOTES) ?></span>
                    <span class="forecast-icon" role="img" aria-label="<?= htmlspecialchars($previewCondition['label'], ENT_QUOTES) ?>">
                        <?php if (is_string($previewCondition['slug'] ?? null)): ?>
                            <img src="weather-icons/<?= htmlspecialchars($previewCondition['slug'], ENT_QUOTES) ?>.svg?v=20261027-looping-icons" alt="" aria-hidden="true" width="44" height="44">
                        <?php else: ?>
                            <?= htmlspecialchars($previewCondition['icon'], ENT_QUOTES) ?>
                        <?php endif; ?>
                    </span>
                    <span class="forecast-temperature"><?= $previewHigh ?> <span class="forecast-low"><?= $previewLow ?></span></span>
                    <span class="forecast-rain"><?= htmlspecialchars($previewRainChance, ENT_QUOTES) ?> rain</span>
                </div>
            <?php endforeach; ?>
            <?php if ($forecastPreviewDays === []): ?>
                <p class="muted forecast-preview-unavailable">Forecast data will appear after the next scheduled weather update.</p>
            <?php endif; ?>
        </div>
        <div class="forecast-preview-footer"><span aria-hidden="true">View details&nbsp; →</span></div>
    </a>



        

    <?php
    // Compare against the closest stored observation within 30 minutes of the one-hour
    // target. Keep timestamp formatting consistent with Open-Meteo's ISO timestamps
    // (T separator); space-separated bounds silently excluded same-day readings.
    $climatePrior = null;
    try {
        if ($current && !empty($current['observed_at'])) {
            $currentTimestamp = strtotime((string)$current['observed_at']);
            if ($currentTimestamp !== false) {
                $targetTimestamp = $currentTimestamp - 3600;
                $windowStart = date('Y-m-d\\TH:i:s', $targetTimestamp - 1800);
                $windowEnd = date('Y-m-d\\TH:i:s', $targetTimestamp + 1800);
                $climatePriorSql = "SELECT temperature_c, dew_point_c, humidity_percent, cloud_cover_percent, rainfall_mm, observed_at
                                    FROM gaugeiq_pressure_readings
                                    WHERE location_id = ? AND observed_at >= ? AND observed_at <= ?
                                      AND (source IS NULL OR source = 'Open-Meteo')";
                $climatePriorParams = [$locationId, $windowStart, $windowEnd];
                if ($activeLocationChangedAt !== '') {
                    $climatePriorSql .= ' AND created_at >= ?';
                    $climatePriorParams[] = $activeLocationChangedAt;
                }
                $climatePriorSql .= ' ORDER BY observed_at ASC, id ASC';
                $climatePriorStmt = $pdo->prepare($climatePriorSql);
                $climatePriorStmt->execute($climatePriorParams);
                $climateCandidates = $climatePriorStmt->fetchAll();
                $closestDistance = PHP_INT_MAX;
                foreach ($climateCandidates as $candidate) {
                    $candidateTimestamp = strtotime((string)($candidate['observed_at'] ?? ''));
                    if ($candidateTimestamp === false) {
                        continue;
                    }
                    $distance = abs($candidateTimestamp - $targetTimestamp);
                    if ($distance < $closestDistance) {
                        $closestDistance = $distance;
                        $climatePrior = $candidate;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Environmental change deltas are optional; keep rendering the dashboard
        // with unavailable deltas if this historical lookup fails.
        $climatePrior = null;
    }
    $climateDelta = static function (string $field) use ($current, $climatePrior): ?float {
        if (!$current || !$climatePrior || !is_numeric($current[$field] ?? null) || !is_numeric($climatePrior[$field] ?? null)) {
            return null;
        }
        return (float)$current[$field] - (float)$climatePrior[$field];
    };
    $dewDelta = $climateDelta('dew_point_c');
    $dewPointGapC = $current ? max(0.0, $temperatureC - $dewPointC) : 0.0;
    $dewPointGapDelta = $current && $climatePrior
        && is_numeric($current['temperature_c'] ?? null)
        && is_numeric($current['dew_point_c'] ?? null)
        && is_numeric($climatePrior['temperature_c'] ?? null)
        && is_numeric($climatePrior['dew_point_c'] ?? null)
        ? $dewPointGapC - max(0.0, (float)$climatePrior['temperature_c'] - (float)$climatePrior['dew_point_c'])
        : null;
    $humidityDelta = $climateDelta('humidity_percent');
    $cloudDelta = $climateDelta('cloud_cover_percent');
    $rainDelta = $climateDelta('rainfall_mm');

    $dewBarRatio = max(0.0, min(1.0, $dewPointC / 25.0));
    $dewPointGapRatio = max(0.0, min(1.0, $dewPointGapC / 5.0));
    $humidityBarRatio = $humidityPercent / 100.0;
    $rainBarRatio = max(0.0, min(1.0, $rainfall24hMm / 10.0));
    $cloudBarRatio = $cloudCoverPercent / 100.0;
    $makeClimateBar = static function (string $label, float $value, string $display, float $ratio, float $scale, ?float $delta, int $deltaDecimals = 0) use ($current): array {
        $deltaRatio = $delta === null ? 0.0 : min(1.0, abs($delta) / $scale);
        return [
            'label' => $label,
            'value' => $value,
            'display' => $display,
            'ratio' => $ratio,
            'delta' => $delta,
            'deltaDisplay' => $delta === null ? '—' : (round($delta, $deltaDecimals) == 0.0 ? '-' : (($delta > 0 ? '+' : '') . number_format($delta, $deltaDecimals))),
            'deltaRatio' => $current ? $deltaRatio : 0.0,
        ];
    };
    $pressureRange = max(0.1, $pressureHigh - $pressureLow);
    $pressureBarRatio = $current
        ? max(0.0, min(1.0, ((float)$current['pressure_hpa'] - $pressureLow) / $pressureRange))
        : 0.0;
    $climateBars = [
        $makeClimateBar('Air pressure', $current ? (float)$current['pressure_hpa'] : 0.0, $current ? number_format((float)$current['pressure_hpa'], 1) : '—', $pressureBarRatio, 5.0, $current ? $change : null, 1) + ['kind' => 'air-pressure', 'historyKey' => 'pressure_hpa'],
        $makeClimateBar('Dew point', $dewPointC, $current ? number_format($dewPointC, 1) . '°C' : '—', $dewBarRatio, 25.0, $dewDelta, 1) + ['historyKey' => 'dew_point_c'],
        $makeClimateBar('Dew point gap', $dewPointGapC, $current ? number_format($dewPointGapC, 1) . '°C' : '—', $dewPointGapRatio, 5.0, $dewPointGapDelta, 1) + ['historyKey' => 'dew_point_gap_c'],
        $makeClimateBar('Humidity', $humidityPercent, $current ? number_format($humidityPercent, 0) . '%' : '—', $humidityBarRatio, 100.0, $humidityDelta) + ['historyKey' => 'humidity_percent'],
        $makeClimateBar('Cloud cover', $cloudCoverPercent, $current ? number_format($cloudCoverPercent, 0) . '%' : '—', $cloudBarRatio, 100.0, $cloudDelta) + ['historyKey' => 'cloud_cover_percent'],
    ];
    if ($current && ($rainfall24hMm > 0.0 || ($rainDelta !== null && abs($rainDelta) > 0.0))) {
        $climateBars[] = $makeClimateBar('Rainfall (24h)', $rainfall24hMm, number_format($rainfall24hMm, 2) . ' mm', $rainBarRatio, 10.0, $rainDelta, 2) + ['kind' => 'current-rain', 'historyKey' => 'rainfall_mm'];
    }

    // Draw compact 24-hour sparklines from readings already stored in the database.
    $climateHistory = [];
    try {
        if ($locationId > 0) {
            $climateLatestSql = "SELECT MAX(observed_at) FROM gaugeiq_pressure_readings WHERE location_id = ?";
            $climateLatestParams = [$locationId];
            if ($activeLocationChangedAt !== '') {
                $climateLatestSql .= ' AND created_at >= ?';
                $climateLatestParams[] = $activeLocationChangedAt;
            }
            $climateLatestStmt = $pdo->prepare($climateLatestSql);
            $climateLatestStmt->execute($climateLatestParams);
            $climateHistoryEnd = strtotime((string)($climateLatestStmt->fetchColumn() ?: ''));
            if ($climateHistoryEnd !== false) {
                $climateHistoryStart = date('Y-m-d\\TH:i:s', $climateHistoryEnd - 86400);
                $climateHistoryEndText = date('Y-m-d\\TH:i:s', $climateHistoryEnd);
                $climateHistorySql = "SELECT pressure_hpa, temperature_c, dew_point_c, humidity_percent, cloud_cover_percent, rainfall_mm, wind_speed_kmh, observed_at
                                      FROM gaugeiq_pressure_readings
                                      WHERE location_id = ? AND observed_at >= ? AND observed_at <= ?";
                $climateHistoryParams = [$locationId, $climateHistoryStart, $climateHistoryEndText];
                if ($activeLocationChangedAt !== '') {
                    $climateHistorySql .= ' AND created_at >= ?';
                    $climateHistoryParams[] = $activeLocationChangedAt;
                }
                $climateHistorySql .= ' ORDER BY observed_at ASC, id ASC';
                $climateHistoryStmt = $pdo->prepare($climateHistorySql);
                $climateHistoryStmt->execute($climateHistoryParams);
                $climateHistory = $climateHistoryStmt->fetchAll();
            }
        }
    } catch (Throwable $e) {
        $climateHistory = [];
    }
    foreach ($climateBars as &$climateBar) {
        $values = [];
        foreach ($climateHistory as $historyRow) {
            if ($climateBar['historyKey'] === 'dew_point_gap_c') {
                $historyValue = is_numeric($historyRow['temperature_c'] ?? null)
                    && is_numeric($historyRow['dew_point_c'] ?? null)
                    ? max(0.0, (float)$historyRow['temperature_c'] - (float)$historyRow['dew_point_c'])
                    : null;
            } else {
                $historyValue = $historyRow[$climateBar['historyKey']] ?? null;
            }
            if (is_numeric($historyValue)) {
                $values[] = (float)$historyValue;
            }
        }
        $points = [];
        $valueCount = count($values);
        if ($valueCount >= 2) {
            $fixedDewGapScale = $climateBar['historyKey'] === 'dew_point_gap_c';
            $minValue = $fixedDewGapScale ? 0.0 : min($values);
            $range = $fixedDewGapScale ? 5.0 : max(0.0001, max($values) - $minValue);
            foreach ($values as $pointIndex => $pointValue) {
                $x = $pointIndex / ($valueCount - 1) * 100;
                $normalisedValue = ($pointValue - $minValue) / $range;
                $y = 22 - (max(0.0, min(1.0, $normalisedValue)) * 18);
                $points[] = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
            }
        }
        $climateBar['sparkline'] = implode(' ', $points);
        $climateBar['sparklineArea'] = $valueCount >= 2 ? '0,23.5 ' . implode(' ', $points) . ' 100,23.5' : '';
        $climateBar['sparklineStartpoint'] = $valueCount >= 2 ? explode(',', $points[0]) : null;
        $climateBar['sparklineEndpoint'] = $valueCount >= 2 ? explode(',', end($points)) : null;
        $climateBar['historyCount'] = $valueCount;
        if ($climateBar['historyKey'] === 'dew_point_c' && $valueCount >= 2) {
            // Map the 15.5°C colour boundary into this sparkline's value scale.
            $dewPointThresholdPosition = (15.5 - $minValue) / $range;
            $climateBar['dewPointThresholdOffset'] = max(0.0, min(1.0, $dewPointThresholdPosition));
            $climateBar['dewPointAllBlue'] = max($values) < 15.5;
            $climateBar['dewPointAllOrange'] = min($values) >= 15.5;
        }
    }
    unset($climateBar);
    ?>
    <section class="card climate-gauge-card" aria-labelledby="climateGaugeTitle">
        <div class="section-heading climate-monitor-heading">
            <div>
                <p class="label" id="climateGaugeTitle">Atmospheric Monitor</p>
                <div class="wind-hud-subtitle">Environmental Telemetry</div>
            </div>
            <details class="climate-graph-selector">
                <summary aria-label="Choose Atmospheric Monitor graphs">Graphs <span aria-hidden="true">⌄</span></summary>
                <div class="climate-graph-selector-menu" aria-label="Choose graphs to display">
                    <label><input type="checkbox" data-climate-graph-option="pressure_hpa" checked> Air pressure</label>
                    <label><input type="checkbox" data-climate-graph-option="dew_point_c" checked> Dew point</label>
                    <label><input type="checkbox" data-climate-graph-option="dew_point_gap_c" checked> Dew point gap</label>
                    <label><input type="checkbox" data-climate-graph-option="humidity_percent" checked> Humidity</label>
                    <label><input type="checkbox" data-climate-graph-option="cloud_cover_percent" checked> Cloud cover</label>
                    <label><input type="checkbox" data-climate-graph-option="rainfall_mm" checked> Rainfall (24h)</label>
                    <label><input type="checkbox" data-climate-graph-option="wvi"> WVI</label>
                </div>
            </details>
        </div>
        <div class="climate-bars" aria-label="Current environmental conditions and one-hour changes">
            <?php foreach ($climateBars as $bar):
                // Use CSS classes rather than inline styles so the bars also render under
                // a Content Security Policy that blocks inline style attributes.
                // A compact segmented gauge keeps the current reading and its trend visually connected.
                $segmentCount = 60;
                $fillSegments = (int)round(min(1.0, max(0.0, (float)$bar['ratio'])) * $segmentCount);
                $changeSegments = min($fillSegments, (int)round(min(1.0, max(0.0, (float)$bar['deltaRatio'])) * $segmentCount));
                $changeStartSegment = $fillSegments - $changeSegments;
                $gaugeRatio = min(1.0, max(0.0, (float)$bar['ratio']));
                // Extend the mobile instrument sweep beyond a semicircle so it
                // follows the broader, open-bottom arc used by the GaugeIQ logo.
                $gaugeStartAngle = deg2rad(200);
                $gaugeSweepAngle = deg2rad(220);
                $gaugeAngle = $gaugeStartAngle - ($gaugeSweepAngle * $gaugeRatio);
                $gaugeEndX = 50 + (46 * cos($gaugeAngle));
                $gaugeEndY = 48 - (46 * sin($gaugeAngle));
                $needleEndX = 50 + (36 * cos($gaugeAngle));
                $needleEndY = 48 - (36 * sin($gaugeAngle));
                $needleBaseX = 50;
                $needleBaseY = 48;
                $needleHalfWidth = 3.9;
                $needlePerpX = $needleHalfWidth * sin($gaugeAngle);
                $needlePerpY = $needleHalfWidth * cos($gaugeAngle);
                $needlePath = 'M ' . number_format($needleBaseX + $needlePerpX, 2, '.', '') . ' ' . number_format($needleBaseY + $needlePerpY, 2, '.', '') .
                    ' L ' . number_format($needleEndX, 2, '.', '') . ' ' . number_format($needleEndY, 2, '.', '') .
                    ' L ' . number_format($needleBaseX - $needlePerpX, 2, '.', '') . ' ' . number_format($needleBaseY - $needlePerpY, 2, '.', '') . ' Z';
                $mobileGaugePath = 'M ' . number_format(50 + (46 * cos($gaugeStartAngle)), 2, '.', '') . ' ' . number_format(48 - (46 * sin($gaugeStartAngle)), 2, '.', '') .
                    ' A 46 46 0 ' . (($gaugeSweepAngle * $gaugeRatio) > M_PI ? '1' : '0') . ' 1 ' . number_format($gaugeEndX, 2, '.', '') . ' ' . number_format($gaugeEndY, 2, '.', '');
                $deltaClass = $bar['delta'] === null ? 'unavailable' : ($bar['delta'] > 0 ? 'rise' : ($bar['delta'] < 0 ? 'fall' : 'steady'));
                // A pressure drop of 0.8 hPa or more over the last hour is the
                // threshold for switching the pressure graph and change indicator to orange.
                $pressureFalling = ($bar['kind'] ?? '') === 'air-pressure'
                    && $bar['delta'] !== null
                    && (float)$bar['delta'] < 0;
                $pressureDropWarning = ($bar['kind'] ?? '') === 'air-pressure'
                    && $bar['delta'] !== null
                    && (float)$bar['delta'] <= -0.8;
                $dewPointGapWarning = ($bar['historyKey'] ?? '') === 'dew_point_gap_c'
                    && (float)$bar['value'] <= 3.0;
            ?>
                <div class="climate-bar-row<?= isset($bar['kind']) ? ' climate-bar-' . htmlspecialchars($bar['kind'], ENT_QUOTES) : '' ?><?= $pressureDropWarning ? ' pressure-drop-warning' : '' ?><?= $pressureFalling ? ' pressure-falling' : '' ?><?= $dewPointGapWarning ? ' dew-point-gap-warning' : '' ?>" data-climate-graph="<?= htmlspecialchars((string)$bar['historyKey'], ENT_QUOTES) ?>">
                    <div class="climate-bar-label"><?= htmlspecialchars($bar['label'], ENT_QUOTES) ?></div>
                    <div class="climate-segment-track" role="img" aria-label="<?= htmlspecialchars($bar['label'] . ': ' . $bar['display'] . ', one-hour change ' . $bar['deltaDisplay'], ENT_QUOTES) ?>">
                        <?php for ($segment = 0; $segment < $segmentCount; $segment++):
                            $segmentClass = $segment >= $fillSegments
                                ? ''
                                : ($segment === $segmentCount - 1
                                    ? 'warning-zone'
                                    : ($segment >= $changeStartSegment ? 'change' : 'active'));
                        ?>
                            <span class="climate-segment<?= $segmentClass !== '' ? ' ' . $segmentClass : '' ?>"></span>
                        <?php endfor; ?>
                    </div>
                    <svg class="climate-mobile-gauge" viewBox="0 0 100 68" preserveAspectRatio="xMidYMid meet" role="img" aria-label="<?= htmlspecialchars($bar['label'] . ': ' . $bar['display'], ENT_QUOTES) ?>">
                        <path class="climate-mobile-gauge-track" d="M 6.71 63.74 A 46 46 0 1 1 93.29 63.74"></path>
                        <path class="climate-mobile-gauge-value" d="<?= htmlspecialchars($mobileGaugePath, ENT_QUOTES) ?>"></path>
                        <g class="climate-mobile-gauge-ticks" aria-hidden="true">
                            <?php for ($tickIndex = 0; $tickIndex <= 12; $tickIndex++):
                                $tickAngle = $gaugeStartAngle - (($tickIndex / 12) * $gaugeSweepAngle);
                                $tickIsMajor = $tickIndex % 3 === 0;
                                $tickInnerRadius = $tickIsMajor ? 36.8 : 39.8;
                                $tickOuterRadius = 43.2;
                                $tickX1 = 50 + ($tickInnerRadius * cos($tickAngle));
                                $tickY1 = 48 - ($tickInnerRadius * sin($tickAngle));
                                $tickX2 = 50 + ($tickOuterRadius * cos($tickAngle));
                                $tickY2 = 48 - ($tickOuterRadius * sin($tickAngle));
                            ?>
                                <line class="<?= $tickIsMajor ? 'major' : 'minor' ?>"
                                      x1="<?= number_format($tickX1, 2, '.', '') ?>" y1="<?= number_format($tickY1, 2, '.', '') ?>"
                                      x2="<?= number_format($tickX2, 2, '.', '') ?>" y2="<?= number_format($tickY2, 2, '.', '') ?>"></line>
                            <?php endfor; ?>
                        </g>
                        <path class="climate-mobile-gauge-needle" d="<?= htmlspecialchars($needlePath, ENT_QUOTES) ?>"></path>
                        <circle class="climate-mobile-gauge-endpoint" cx="<?= number_format($gaugeEndX, 2, '.', '') ?>" cy="<?= number_format($gaugeEndY, 2, '.', '') ?>" r="2"></circle>
                        <circle class="climate-mobile-gauge-pivot" cx="50" cy="48" r="6.2"></circle>
                    </svg>
                    <strong class="climate-bar-change <?= $deltaClass ?>"><?= htmlspecialchars($bar['deltaDisplay'], ENT_QUOTES) ?></strong>
                    <strong class="climate-bar-value"><?= htmlspecialchars($bar['display'], ENT_QUOTES) ?></strong>
                    <?php if ($bar['sparkline'] !== ''): ?>
                        <svg class="climate-bar-sparkline" viewBox="0 0 100 24" preserveAspectRatio="none" role="img" aria-label="<?= htmlspecialchars($bar['label'] . ' trend over the last 24 hours, based on ' . $bar['historyCount'] . ' stored readings', ENT_QUOTES) ?>">
                            <?php if (($bar['historyKey'] ?? '') === 'dew_point_c'): ?>
                                <defs>
                                    <?php
                                    $dewOffset = (float)($bar['dewPointThresholdOffset'] ?? 0.5);
                                    $dewBoundary = number_format($dewOffset * 100, 4, '.', '') . '%';
                                    $dewLineStops = ($bar['dewPointAllBlue'] ?? false)
                                        ? '<stop offset="0%" stop-color="#35c4eb"/><stop offset="100%" stop-color="#35c4eb"/>'
                                        : (($bar['dewPointAllOrange'] ?? false)
                                            ? '<stop offset="0%" stop-color="#ffc184"/><stop offset="100%" stop-color="#ffc184"/>'
                                            : '<stop offset="' . $dewBoundary . '" stop-color="#35c4eb"/><stop offset="' . $dewBoundary . '" stop-color="#ffc184"/>');
                                    $dewAreaStops = ($bar['dewPointAllBlue'] ?? false)
                                        ? '<stop offset="0%" stop-color="#35c4eb" stop-opacity=".09"/><stop offset="100%" stop-color="#35c4eb" stop-opacity=".09"/>'
                                        : (($bar['dewPointAllOrange'] ?? false)
                                            ? '<stop offset="0%" stop-color="#ffc184" stop-opacity=".09"/><stop offset="100%" stop-color="#ffc184" stop-opacity=".09"/>'
                                            : '<stop offset="' . $dewBoundary . '" stop-color="#35c4eb" stop-opacity=".09"/><stop offset="' . $dewBoundary . '" stop-color="#ffc184" stop-opacity=".09"/>');
                                    ?>
                                    <linearGradient id="dewPointZoneLine" x1="0" y1="22" x2="0" y2="4" gradientUnits="userSpaceOnUse"><?= $dewLineStops ?></linearGradient>
                                    <linearGradient id="dewPointZoneArea" x1="0" y1="22" x2="0" y2="4" gradientUnits="userSpaceOnUse"><?= $dewAreaStops ?></linearGradient>
                                </defs>
                            <?php endif; ?>
                            <line class="climate-sparkline-gridline" x1="0" y1="6" x2="100" y2="6"></line>
                            <line class="climate-sparkline-gridline" x1="0" y1="12" x2="100" y2="12"></line>
                            <line class="climate-sparkline-gridline" x1="0" y1="18" x2="100" y2="18"></line>
                            <polygon class="climate-sparkline-area" points="<?= htmlspecialchars($bar['sparklineArea'], ENT_QUOTES) ?>"<?= ($bar['historyKey'] ?? '') === 'dew_point_c' ? ' style="fill:url(#dewPointZoneArea)"' : '' ?>></polygon>
                            <line class="climate-sparkline-baseline" x1="0" y1="23.5" x2="100" y2="23.5"></line>
                            <?php if (is_array($bar['sparklineEndpoint'])): ?>
                                <line class="climate-sparkline-current-guide" x1="<?= htmlspecialchars($bar['sparklineEndpoint'][0], ENT_QUOTES) ?>" y1="<?= htmlspecialchars($bar['sparklineEndpoint'][1], ENT_QUOTES) ?>" x2="<?= htmlspecialchars($bar['sparklineEndpoint'][0], ENT_QUOTES) ?>" y2="23.5"></line>
                            <?php endif; ?>
                            <polyline points="<?= htmlspecialchars($bar['sparkline'], ENT_QUOTES) ?>"<?= ($bar['historyKey'] ?? '') === 'dew_point_c' ? ' style="stroke:url(#dewPointZoneLine)"' : '' ?>></polyline>
                            <?php if (is_array($bar['sparklineStartpoint'])): ?>
                                <circle class="climate-sparkline-startpoint" cx="<?= htmlspecialchars($bar['sparklineStartpoint'][0], ENT_QUOTES) ?>" cy="<?= htmlspecialchars($bar['sparklineStartpoint'][1], ENT_QUOTES) ?>" r="1"></circle>
                            <?php endif; ?>
                            <?php if (is_array($bar['sparklineEndpoint'])): ?>
                                <circle class="climate-sparkline-endpoint" cx="<?= htmlspecialchars($bar['sparklineEndpoint'][0], ENT_QUOTES) ?>" cy="<?= htmlspecialchars($bar['sparklineEndpoint'][1], ENT_QUOTES) ?>" r="1.6"></circle>
                            <?php endif; ?>
                        </svg>
                    <?php else: ?>
                        <div class="climate-bar-sparkline-unavailable">24-hour trend unavailable</div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div class="climate-bar-row climate-bar-wvi" data-climate-graph="wvi">
                <div class="climate-bar-label">Weather Volatility Index</div>
                <div class="climate-segment-track" role="img" aria-label="Weather Volatility Index segmented gauge"><?php for ($segment = 0; $segment < 60; $segment++): ?><span class="climate-segment"></span><?php endfor; ?></div>
                <svg class="climate-mobile-gauge" viewBox="0 0 100 68" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Weather Volatility Index gauge">
                    <path class="climate-mobile-gauge-track" d="M 6.71 63.74 A 46 46 0 1 1 93.29 63.74"></path>
                    <path class="climate-mobile-gauge-value" id="climateWviGaugeValue" d="M 4 48"></path>
                    <g class="climate-mobile-gauge-ticks" aria-hidden="true">
                        <?php for ($tickIndex = 0; $tickIndex <= 12; $tickIndex++):
                            $tickAngle = deg2rad(200) - (($tickIndex / 12) * deg2rad(220));
                            $tickIsMajor = $tickIndex % 3 === 0;
                            $tickInnerRadius = $tickIsMajor ? 36.8 : 39.8;
                            $tickOuterRadius = 43.2;
                            $tickX1 = 50 + ($tickInnerRadius * cos($tickAngle));
                            $tickY1 = 48 - ($tickInnerRadius * sin($tickAngle));
                            $tickX2 = 50 + ($tickOuterRadius * cos($tickAngle));
                            $tickY2 = 48 - ($tickOuterRadius * sin($tickAngle));
                        ?>
                            <line class="<?= $tickIsMajor ? 'major' : 'minor' ?>"
                                  x1="<?= number_format($tickX1, 2, '.', '') ?>" y1="<?= number_format($tickY1, 2, '.', '') ?>"
                                  x2="<?= number_format($tickX2, 2, '.', '') ?>" y2="<?= number_format($tickY2, 2, '.', '') ?>"></line>
                        <?php endfor; ?>
                    </g>
                    <path class="climate-mobile-gauge-needle" id="climateWviNeedle" d="M 50 48 L 50 12"></path>
                    <circle class="climate-mobile-gauge-endpoint" id="climateWviEndpoint" cx="4" cy="48" r="2"></circle>
                    <circle class="climate-mobile-gauge-pivot" cx="50" cy="48" r="6.2"></circle>
                </svg>
                <strong class="climate-bar-change" id="climateWviChange">—</strong>
                <strong class="climate-bar-value" id="climateWviValue">—</strong>
                <svg class="climate-bar-sparkline" viewBox="0 0 100 24" preserveAspectRatio="none" role="img" aria-label="WVI trend over the last 24 hours">
                    <polygon class="climate-sparkline-area" id="climateWviArea" points=""></polygon>
                    <line class="climate-sparkline-baseline" x1="0" y1="23.5" x2="100" y2="23.5"></line>
                    <line class="climate-sparkline-current-guide" id="climateWviGuide" x1="100" y1="4" x2="100" y2="23.5"></line>
                    <polyline id="climateWviLine" points=""></polyline>
                    <circle class="climate-sparkline-startpoint" id="climateWviStart" cx="0" cy="22" r="0"></circle>
                    <circle class="climate-sparkline-endpoint" id="climateWviEnd" cx="100" cy="22" r="0"></circle>
                </svg>
            </div>
        </div>
    </section>





    <section class="measurement-grid">


        <?php
        $windSpeed = $current ? max(0.0, (float)$current['wind_speed_kmh']) : 0.0;
        $windGust = $current && is_numeric($current['wind_gusts_kmh'] ?? null) ? max(0.0, (float)$current['wind_gusts_kmh']) : null;
$windSpeedChange1h = null;
$windGustChange1h = null;
if ($current && !empty($current['observed_at'])) {
    try {
        $windObservedAt = new DateTimeImmutable((string)$current['observed_at']);
        $windPreviousSql = "SELECT wind_speed_kmh, wind_gusts_kmh FROM gaugeiq_pressure_readings
                            WHERE location_id = ? AND observed_at <= ? AND observed_at >= ?
                              AND (source IS NULL OR source = 'Open-Meteo')
                              AND wind_speed_kmh IS NOT NULL";
        if ($activeLocationChangedAt !== '') $windPreviousSql .= ' AND created_at >= ?';
        $windPreviousSql .= ' ORDER BY observed_at DESC LIMIT 1';
        $windPreviousStmt = $pdo->prepare($windPreviousSql);
        // Stored Open-Meteo timestamps use an ISO 'T' separator. Match that
        // format in the bounds so string comparisons find the prior reading.
        $windPreviousParams = [
            $locationId,
            $windObservedAt->modify('-45 minutes')->format('Y-m-d\\TH:i:s'),
            $windObservedAt->modify('-90 minutes')->format('Y-m-d\\TH:i:s')
        ];
        if ($activeLocationChangedAt !== '') $windPreviousParams[] = $activeLocationChangedAt;
        $windPreviousStmt->execute($windPreviousParams);
        $windPrevious = $windPreviousStmt->fetch();
        if ($windPrevious) {
            $windSpeedChange1h = $windSpeed - (float)$windPrevious['wind_speed_kmh'];
            if ($windGust !== null && is_numeric($windPrevious['wind_gusts_kmh'] ?? null)) {
                $windGustChange1h = $windGust - (float)$windPrevious['wind_gusts_kmh'];
            }
        }
    } catch (Throwable $e) {
        $windSpeedChange1h = null;
        $windGustChange1h = null;
    }
}
        $windSpeedChangeDisplay = $windSpeedChange1h === null
            ? '—'
            : (round($windSpeedChange1h, 1) == 0.0 ? '-' : (($windSpeedChange1h > 0 ? '+' : '') . number_format($windSpeedChange1h, 1)));
        $windSpeedChangeClass = $windSpeedChange1h === null
            ? 'unavailable'
            : ($windSpeedChange1h > 0 ? 'rise' : ($windSpeedChange1h < 0 ? 'fall' : 'steady'));
        $windSpeedDisplay = $current ? number_format($windSpeed, 1) : '—';
        $windDegrees = $current ? fmod((float)$current['wind_direction_degrees'] + 360.0, 360.0) : 0.0;
        $windDirection = $current ? PressureService::directionLabel($windDegrees) : '—';
        $windToDegrees = fmod($windDegrees + 180.0, 360.0);
        $windGaugePoint = static function (float $angle, float $radius): array {
            $radians = deg2rad($angle);
            return [50.0 + cos($radians) * $radius, 50.0 + sin($radians) * $radius];
        };

        // Match the Atmospheric Monitor's semicircular gauge and use the same
        // stored 24-hour readings for the wind-speed trend graph.
        // Match the shared 220-degree GaugeIQ mobile instrument.
        $windSpeedRatio = $current ? max(0.0, min(1.0, $windSpeed / 60.0)) : 0.0;
        $windGaugeStartAngle = deg2rad(200);
        $windGaugeSweepAngle = deg2rad(220);
        $windSpeedGaugeAngle = $windGaugeStartAngle - ($windGaugeSweepAngle * $windSpeedRatio);
        $windSpeedGaugeEndX = 50.0 + (46.0 * cos($windSpeedGaugeAngle));
        $windSpeedGaugeEndY = 48.0 - (46.0 * sin($windSpeedGaugeAngle));
        $windSpeedNeedleEndX = 50.0 + (36.0 * cos($windSpeedGaugeAngle));
        $windSpeedNeedleEndY = 48.0 - (36.0 * sin($windSpeedGaugeAngle));
        $windNeedleHalfWidth = 3.9;
        $windNeedlePerpX = $windNeedleHalfWidth * sin($windSpeedGaugeAngle);
        $windNeedlePerpY = $windNeedleHalfWidth * cos($windSpeedGaugeAngle);
        $windSpeedNeedlePath = 'M ' . number_format(50 + $windNeedlePerpX, 2, '.', '') . ' ' . number_format(48 + $windNeedlePerpY, 2, '.', '') .
            ' L ' . number_format($windSpeedNeedleEndX, 2, '.', '') . ' ' . number_format($windSpeedNeedleEndY, 2, '.', '') .
            ' L ' . number_format(50 - $windNeedlePerpX, 2, '.', '') . ' ' . number_format(48 - $windNeedlePerpY, 2, '.', '') . ' Z';
        $windSpeedGaugePath = 'M ' . number_format(50 + (46 * cos($windGaugeStartAngle)), 2, '.', '') . ' ' . number_format(48 - (46 * sin($windGaugeStartAngle)), 2, '.', '') .
            ' A 46 46 0 ' . (($windGaugeSweepAngle * $windSpeedRatio) > M_PI ? '1' : '0') . ' 1 ' .
            number_format($windSpeedGaugeEndX, 2, '.', '') . ' ' . number_format($windSpeedGaugeEndY, 2, '.', '');

        $windSpeedTrendValues = [];
        foreach ($climateHistory as $windHistoryRow) {
            if (is_numeric($windHistoryRow['wind_speed_kmh'] ?? null)) {
                $windSpeedTrendValues[] = (float)$windHistoryRow['wind_speed_kmh'];
            }
        }
        $windSpeedTrendCount = count($windSpeedTrendValues);
        $windSpeedTrendPoints = [];
        if ($windSpeedTrendCount >= 2) {
            $windSpeedTrendMin = min($windSpeedTrendValues);
            $windSpeedTrendRange = max(0.0001, max($windSpeedTrendValues) - $windSpeedTrendMin);
            foreach ($windSpeedTrendValues as $windPointIndex => $windPointValue) {
                $windX = $windPointIndex / ($windSpeedTrendCount - 1) * 100;
                $windY = 22 - (($windPointValue - $windSpeedTrendMin) / $windSpeedTrendRange * 18);
                $windSpeedTrendPoints[] = number_format($windX, 2, '.', '') . ',' . number_format($windY, 2, '.', '');
            }
        }
        $windSpeedTrendLine = implode(' ', $windSpeedTrendPoints);
        $windSpeedTrendArea = $windSpeedTrendCount >= 2 ? '0,23.5 ' . $windSpeedTrendLine . ' 100,23.5' : '';
        $windSpeedTrendStart = $windSpeedTrendCount >= 2 ? explode(',', $windSpeedTrendPoints[0]) : null;
        $windSpeedTrendEnd = $windSpeedTrendCount >= 2 ? explode(',', end($windSpeedTrendPoints)) : null;
        ?>
        <article class="card metric-card wind-gauge-card wind-hud-card">
            <div class="wind-hud-heading">
                <div>
                    <p class="label">Wind</p>
                    <div class="wind-hud-subtitle">WIND DIRECTION</div>
                </div>
                <button type="button" class="wind-hud-compass-switch compass-status-toggle top-status-indicator is-off" id="windCompassButton" aria-label="Compass off. Activate to enable compass" title="Toggle compass" aria-pressed="false"><span class="top-status-dash" aria-hidden="true"></span><span class="compass-status-label">COMPASS</span></button>
            </div>
            <div class="wind-compass-onboarding" id="windCompassOnboarding" hidden role="status" aria-live="polite">Tap <strong>COMPASS</strong> to enable wind direction and rain radar orientation.</div>
            <div id="windCardContent">
            <div class="wind-hud-top-layout">
                <div class="wind-hud-compass-column">
            <div class="wind-hud-vector" role="img" aria-label="<?= $current ? htmlspecialchars('Wind from ' . $windDirection . ' at ' . number_format($windDegrees, 0) . ' degrees, travelling towards ' . PressureService::directionLabel($windToDegrees) . ' at ' . number_format($windToDegrees, 0) . ' degrees', ENT_QUOTES) : 'Wind direction unavailable' ?>">
                <svg viewBox="80 0 180 180" preserveAspectRatio="xMidYMid meet" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="windHudVectorLine" x1="0" y1="1" x2="0" y2="0">
                            <stop offset="0%" stop-color="#ffad55"></stop>
                            <stop offset="52%" stop-color="#62c9ff"></stop>
                            <stop offset="100%" stop-color="#249bff"></stop>
                        </linearGradient>
                        <linearGradient id="windHudArrow" x1="0" y1="1" x2="0" y2="0">
                            <stop offset="0%" stop-color="#75d8ff"></stop>
                            <stop offset="100%" stop-color="#249bff"></stop>
                        </linearGradient>
                        <linearGradient id="windHudGlass" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#102741" stop-opacity=".70"></stop>
                            <stop offset="100%" stop-color="#051225" stop-opacity=".60"></stop>
                        </linearGradient>
                        <radialGradient id="windHudGlow" cx="50%" cy="-20%" r="54%">
                            <stop offset="0%" stop-color="#125b91" stop-opacity=".10"></stop>
                            <stop offset="100%" stop-color="#125b91" stop-opacity="0"></stop>
                        </radialGradient>
                    </defs>
                    <rect class="wind-hud-vector-panel" x="1" y="1" width="338" height="178" rx="11" fill="url(#windHudGlass)" stroke="#75a4d3" stroke-opacity=".16"></rect>
                    <rect x="1" y="1" width="338" height="178" rx="11" fill="url(#windHudGlow)" pointer-events="none"></rect>
                    <g class="wind-hud-vector-grid" aria-hidden="true">
                        <path d="M18 90H322 M170 12V168" stroke-dasharray="2 7"></path>
                        <path d="M55 24L285 156 M55 156L285 24" stroke-dasharray="2 9" opacity=".45"></path>
                    </g>
                    <g class="wind-hud-vector-arrow" data-wind-to-degrees="<?= number_format($windToDegrees, 2, '.', '') ?>" transform="rotate(<?= number_format($windToDegrees, 2, '.', '') ?> 170 90)">
                        <path d="M170 126V61" stroke="url(#windHudVectorLine)" stroke-width="3.5" stroke-linecap="round"></path>
                        <circle cx="170" cy="126" r="10" fill="#ffad55" opacity=".12"></circle>
                        <path class="wind-hud-direction-pulse" d="M170 121.5 L173.8 128.5 L166.2 128.5 Z" fill="#a3e635" stroke="#a3e635" stroke-width="1" stroke-linejoin="round" style="--wind-pulse-duration:<?= number_format(max(0.9, min(3.2, 3.2 - (min(60.0, $windSpeed) * 0.04))), 2, '.', '') ?>s"></path>
                        <circle cx="170" cy="90" r="2.2" fill="#d8f2ff" opacity=".75"></circle>
                        <circle cx="170" cy="126" r="4.5" fill="#ffad55" stroke="#ffe1ba" stroke-width="1"></circle>
                        <path d="M162 67L170 47L178 67L170 62Z" fill="url(#windHudArrow)" stroke="#8bdcff" stroke-width="1"></path>
                    </g>
                    <text class="wind-hud-direction-corner wind-hud-direction-from" x="86" y="17" text-anchor="start">HDG</text>
                    <text class="wind-hud-direction-corner wind-hud-compass-heading" x="254" y="17" text-anchor="end" visibility="hidden">—</text>
                    <text class="wind-hud-direction-corner wind-hud-direction-from" x="86" y="155" text-anchor="start">FROM</text>
                    <text class="wind-hud-direction-corner wind-hud-direction-from" x="86" y="168" text-anchor="start"><?= $current ? number_format($windDegrees, 0) . '°' : '—' ?></text>
                    <text class="wind-hud-direction-corner wind-hud-direction-towards" x="254" y="155" text-anchor="end">ONTO</text>
                    <text class="wind-hud-direction-corner wind-hud-direction-towards-degrees" x="254" y="168" text-anchor="end"><?= $current ? number_format($windToDegrees, 0) . '°' : '—' ?></text>
                </svg>
            </div>
                </div>
                <div class="wind-hud-speed-history" aria-label="Wind speed gauge">
                <div class="wind-hud-speed-history-content climate-gauge-card wind-speed-instrument-scope">
                    <div class="climate-bar-row wind-speed-instrument-row">
                        <?php $anemometerSpinDuration = $windSpeed <= 0.2 ? '0s' : number_format(max(0.45, min(6.5, 13.0 / ($windSpeed + 0.8))), 2, '.', '') . 's'; ?>
                        <div class="wind-anemometer-stack">
                            <div class="wind-anemometer-hud wind-anemometer-3d" role="img"
                                 aria-label="<?= $current ? htmlspecialchars('Three-dimensional perspective wireframe anemometer rotating in response to wind speed, ' . number_format($windSpeed, 1) . ' kilometres per hour', ENT_QUOTES) : 'Wind speed unavailable' ?>"
                                 data-wind-speed="<?= number_format($windSpeed, 2, '.', '') ?>" data-wind-gust="<?= $windGust === null ? '' : number_format($windGust, 2, '.', '') ?>">
                                <canvas class="wind-anemometer-3d-canvas" aria-hidden="true"></canvas>
                            </div>
                        </div>
                        <div class="wind-telemetry" aria-label="Wind speed and gust readings">
                            <div class="wind-telemetry-row">
                                <span class="wind-telemetry-label">SPEED</span>
                                <strong class="wind-telemetry-change <?= $windSpeedChangeClass ?>"><?= htmlspecialchars($windSpeedChangeDisplay, ENT_QUOTES) ?></strong>
                                <strong class="wind-telemetry-value"><?= htmlspecialchars($windSpeedDisplay, ENT_QUOTES) ?> <small>km/h</small></strong>
                            </div>
                            <div class="wind-telemetry-row">
                                <span class="wind-telemetry-label">GUST</span>
                                <strong class="wind-telemetry-change <?= $windGustChange1h === null ? 'unavailable' : ($windGustChange1h > 0 ? 'rise' : ($windGustChange1h < 0 ? 'fall' : 'steady')) ?>"><?= $windGustChange1h === null ? '—' : (round($windGustChange1h, 1) == 0.0 ? '-' : (($windGustChange1h > 0 ? '+' : '') . number_format($windGustChange1h, 1))) ?></strong>
                                <strong class="wind-telemetry-value"><?= $windGust === null ? '—' : number_format($windGust, 1) ?> <small>km/h</small></strong>
                            </div>
                        </div>

                    </div>
                    </div>
                </div>
            </div> <!-- .wind-hud-top-layout -->
            <div class="wind-hud-graph-panel" aria-label="24-hour wind speed trend">
                <div class="wind-hud-graph-heading">WIND SPEED · 24 HOURS</div>
                        <?php if ($windSpeedTrendCount >= 2): ?>
                            <svg class="climate-bar-sparkline <?= $windSpeed < 15 ? 'wind-speed-band-blue' : 'wind-speed-band-orange' ?>" viewBox="0 0 100 24" preserveAspectRatio="none" role="img" aria-label="<?= htmlspecialchars('Wind speed trend over the last 24 hours, based on ' . $windSpeedTrendCount . ' stored readings', ENT_QUOTES) ?>">
                                <polygon class="climate-sparkline-area" points="<?= htmlspecialchars($windSpeedTrendArea, ENT_QUOTES) ?>"></polygon>
                                <line class="climate-sparkline-baseline" x1="0" y1="23.5" x2="100" y2="23.5"></line>
                                <line class="climate-sparkline-current-guide" x1="<?= htmlspecialchars($windSpeedTrendEnd[0], ENT_QUOTES) ?>" y1="<?= htmlspecialchars($windSpeedTrendEnd[1], ENT_QUOTES) ?>" x2="<?= htmlspecialchars($windSpeedTrendEnd[0], ENT_QUOTES) ?>" y2="23.5"></line>
                                <polyline points="<?= htmlspecialchars($windSpeedTrendLine, ENT_QUOTES) ?>"></polyline>
                                <circle class="climate-sparkline-startpoint" cx="<?= htmlspecialchars($windSpeedTrendStart[0], ENT_QUOTES) ?>" cy="<?= htmlspecialchars($windSpeedTrendStart[1], ENT_QUOTES) ?>" r="1"></circle>
                                <circle class="climate-sparkline-endpoint" cx="<?= htmlspecialchars($windSpeedTrendEnd[0], ENT_QUOTES) ?>" cy="<?= htmlspecialchars($windSpeedTrendEnd[1], ENT_QUOTES) ?>" r="1.6"></circle>
                            </svg>
                        <?php else: ?>
                            <div class="climate-bar-sparkline-unavailable">24-hour wind history unavailable</div>
                        <?php endif; ?>
            </div>
            </div>
            <div class="mth-footer wind-card-footer"><span>G-IQ // WIND-01</span><button type="button" class="mth-compact-toggle" id="windCardCompactToggle" aria-expanded="true" aria-controls="windCardContent" aria-label="Minimise wind telemetry" title="Minimise wind telemetry"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button><span>WIND TELEMETRY</span></div>
        </article>
    </section>

    <?php if (is_array($rainfallNowcast)): ?>
        <?php
        $nowcastStatus = (string)($rainfallNowcast['status'] ?? 'clear');
        $nowcastFrames = is_array($rainfallNowcast['frames'] ?? null) ? array_values(array_filter($rainfallNowcast['frames'], 'is_array')) : [];
        $nowcastUpdatedAt = strtotime((string)($rainfallNowcast['updated_at'] ?? ''));
        $filterRadarFrameByDisplayThreshold = static function (array $frame): array {
            $cells = is_array($frame['rain_cells'] ?? null) ? $frame['rain_cells'] : [];
            $frame['rain_cells'] = array_values(array_filter($cells, static function ($cell): bool {
                if (!is_array($cell)) return false;
                $amount = $cell['rainfall_mm_per_hour'] ?? $cell['precipitation_mm_per_hour'] ?? $cell['precipitation_mm'] ?? null;
                return is_numeric($amount) && (float)$amount >= 0.2;
            }));
            foreach (['nearest_rain_precipitation_mm_per_hour', 'nearest_rain_precipitation_mm', 'local_precipitation_mm_per_hour', 'local_precipitation_mm'] as $amountKey) {
                if (is_numeric($frame[$amountKey] ?? null) && (float)$frame[$amountKey] < 0.2) {
                    $frame[$amountKey] = 0.0;
                    if (str_starts_with($amountKey, 'nearest_rain_')) {
                        $frame['nearest_rain_km'] = null;
                        $frame['nearest_rain_precipitation_mm_per_hour'] = null;
                        $frame['nearest_rain_precipitation_mm'] = null;
                    }
                }
            }
            return $frame;
        };
        $radarFrame = isset($nowcastFrames[0]) ? $filterRadarFrameByDisplayThreshold($nowcastFrames[0]) : [];
        $radarCurrentFrame = $radarFrame !== [] ? $radarFrame : null;
        $radarCells = is_array($radarFrame['rain_cells'] ?? null) ? $radarFrame['rain_cells'] : [];
        $radarNearestKm = is_numeric($radarFrame['nearest_rain_km'] ?? null) ? (float)$radarFrame['nearest_rain_km'] : null;
        $radarNearestAmount = is_numeric($radarFrame['nearest_rain_precipitation_mm_per_hour'] ?? $radarFrame['nearest_rain_precipitation_mm'] ?? null) ? (float)($radarFrame['nearest_rain_precipitation_mm_per_hour'] ?? $radarFrame['nearest_rain_precipitation_mm']) : null;
        $radarNearestEcmwfAmount = is_numeric($radarFrame['rain_cells'][0]['ecmwf_precipitation_mm_per_hour'] ?? null) ? (float)$radarFrame['rain_cells'][0]['ecmwf_precipitation_mm_per_hour'] : null;
        $radarLocalAmount = !$nowcastIsStale && is_numeric($radarFrame['local_precipitation_mm_per_hour'] ?? $radarFrame['local_precipitation_mm'] ?? null) ? max(0.0, (float)($radarFrame['local_precipitation_mm_per_hour'] ?? $radarFrame['local_precipitation_mm'])) : null;
        if ($radarLocalAmount !== null && $radarLocalAmount < 0.2) $radarLocalAmount = null;
        $radarLocalHasRain = $radarLocalAmount !== null && $radarLocalAmount > 0.0;
        $radarHasRainForecast = $radarCells !== [] || ($radarNearestAmount !== null && $radarNearestAmount > 0.0);
        $forecastScanAmounts = [];
        foreach (array_slice($nowcastFrames, 0, 2) as $forecastScanFrame) {
            $forecastScanValue = $forecastScanFrame['local_precipitation_mm_per_hour'] ?? $forecastScanFrame['local_precipitation_mm'] ?? null;
            if (is_numeric($forecastScanValue)) {
                $forecastScanAmounts[] = max(0.0, (float)$forecastScanValue) >= 0.2 ? (float)$forecastScanValue : 0.0;
            }
        }
        $forecastScanHasData = $forecastScanAmounts !== [];
        $forecastScanHasRain = array_filter($forecastScanAmounts, static fn(float $amount): bool => $amount > 0.0) !== [];
        $radarHasUsableReadings = $radarLocalAmount !== null || $radarNearestAmount !== null || $forecastScanHasData;
        // Minimise the radar only when fresh, usable observations confirm that
        // neither the current scan nor any available forecast frame contains rain.
        $radarRainDetectionFrames = $nowcastFrames;
        if (is_array($rainfallNowcast['current_frame'] ?? null) && $rainfallNowcast['current_frame'] !== []) {
            $radarRainDetectionFrames[] = $filterRadarFrameByDisplayThreshold($rainfallNowcast['current_frame']);
        }
        $radarHasRainDetected = false;
        foreach ($radarRainDetectionFrames as $rainDetectionFrame) {
            $localRain = $rainDetectionFrame['local_precipitation_mm_per_hour'] ?? $rainDetectionFrame['local_precipitation_mm'] ?? null;
            $nearestRain = $rainDetectionFrame['nearest_rain_precipitation_mm_per_hour'] ?? $rainDetectionFrame['nearest_rain_precipitation_mm'] ?? null;
            if ((is_numeric($localRain) && (float)$localRain >= 0.2) ||
                (is_numeric($nearestRain) && (float)$nearestRain >= 0.2)) {
                $radarHasRainDetected = true;
                break;
            }
            foreach (($rainDetectionFrame['rain_cells'] ?? []) as $rainDetectionCell) {
                $cellRain = is_array($rainDetectionCell)
                    ? ($rainDetectionCell['precipitation_mm_per_hour'] ?? $rainDetectionCell['precipitation_mm'] ?? null)
                    : null;
                if (is_numeric($cellRain) && (float)$cellRain >= 0.2) {
                    $radarHasRainDetected = true;
                    break 2;
                }
            }
        }
        $radarInitiallyCompact = !$nowcastIsStale && $radarHasUsableReadings && !$radarHasRainDetected;
        $radarSystemStatus = $nowcastIsStale ? 'offline' : ($radarHasUsableReadings ? 'online' : 'no-data');
        $radarSystemStatusLabel = match ($radarSystemStatus) {
            'online' => 'ONLINE',
            'no-data' => 'NO DATA',
            default => 'OFFLINE',
        };
        $showForecastScan = $forecastScanHasRain;
        $rainfallDisplayUnit = (int)($rainfallNowcast['schema_version'] ?? 1) >= 2 ? 'mm/h' : 'mm';
        $radarTrend = (string)($rainfallNowcast['rain_footprint_trend'] ?? 'not_assessed');
        $radarTrendLabel = match ($radarTrend) {
            'closing' => 'Moving closer',
            'receding' => 'Moving away',
            'steady' => 'Staying roughly the same',
            default => 'ⓘ',
        };
        $consistency = (string)($rainfallNowcast['forecast_consistency'] ?? 'no_signal');
        $consistencyLabel = match ($consistency) {
            'persistent' => 'Persistent',
            'developing' => 'Developing',
            'fading' => 'Fading',
            default => 'No consistent rain signal',
        };
        // Radar echo cells are rendered once by the client from the embedded scan data.
        $radarCellMarkup = '';

        if ($h60bRadarActive) {
            // H60B is categorical observed data: do not invent a local mm/h value.
            $radarFrame = $nowcastFrames[0] ?? [];
            $radarCurrentFrame = $radarFrame !== [] ? $radarFrame : null;
            $radarCells = is_array($radarFrame['rain_cells'] ?? null) ? $radarFrame['rain_cells'] : [];
            $radarNearestKm = is_numeric($radarFrame['nearest_wet_distance_km'] ?? $radarFrame['nearest_rain_km'] ?? null)
                ? (float)($radarFrame['nearest_wet_distance_km'] ?? $radarFrame['nearest_rain_km'])
                : null;
            $radarNearestAmount = null;
            $radarWetPixelsWithin600 = (int)($radarFrame['wet_pixels_within_600km'] ?? 0);
            $radarNearestIntensityLabel = is_string($radarFrame['nearest_wet_intensity'] ?? null)
                ? strtoupper(str_replace('_', ' ', (string)$radarFrame['nearest_wet_intensity']))
                : ($radarWetPixelsWithin600 > 0 ? 'BEYOND 50 KM' : 'NO WET PIXELS');
            $radarEmptyMessage = $radarNearestKm !== null && $radarNearestKm > 50.0
                ? 'Nearest classified precipitation is ' . number_format($radarNearestKm, 0) . ' km away, outside the 50 km radar display range.'
                : ($radarWetPixelsWithin600 === 0
                    ? 'No classified H60B precipitation detected within 600 km of this location.'
                    : 'No classified H60B precipitation footprint within the 50 km radar display range.');
            $radarObservationAt = strtotime((string)($radarFrame['time'] ?? ''));
            $radarLocalAmount = null;
            $radarHasRainForecast = false;
            $radarHasUsableReadings = true;
            $radarHasRainDetected = false;
            foreach ($nowcastFrames as $observedRadarFrame) {
                if (is_string($observedRadarFrame['nearest_rain_intensity'] ?? null)) {
                    $radarHasRainDetected = true;
                    break;
                }
            }
            $radarInitiallyCompact = !$radarHasRainDetected;
            $radarSystemStatus = 'online';
            $radarSystemStatusLabel = 'ONLINE';
            $showForecastScan = false;
            $rainfallDisplayUnit = '';
            $radarTrend = (string)($rainfallNowcast['rain_footprint_trend'] ?? 'not_assessed');
            $radarTrendLabel = match ($radarTrend) {
                'closing' => 'Moving closer',
                'receding' => 'Moving away',
                'steady' => 'Movement detected',
                default => 'Not enough observations',
            };
            $consistency = 'observed';
            $consistencyLabel = 'Observed';
        } else {
            $radarCurrentFrame = $radarFrame !== [] ? $radarFrame : null;
            $radarEmptyMessage = match ((string)($rainfallNowcast['status'] ?? '')) {
                'insufficient_h60b_motion' => 'Not enough reliable H60B movement observations to project a forecast footprint.',
                'h60b_observation_stale' => 'The latest H60B observation is too old to project safely.',
                default => 'No same-time spatial overlap between the projected H60B footprint and ECMWF forecast.',
            };
            $radarTrendLabel = match ($radarTrend) {
                'closing' => 'Moving closer',
                'receding' => 'Moving away',
                default => 'Insufficient observations',
            };
        }
        $h60bFeedUsable = in_array((string)$eumetsatObservationHealth['status'], ['online', 'delayed'], true);
        $radarSystemStatus = (!$ecmwfNowcastIsStale && $h60bFeedUsable)
            ? ($eumetsatObservationHealth['status'] === 'online' ? 'online' : 'warning')
            : 'warning';
        $radarSystemStatusLabel = $radarSystemStatus === 'online' ? 'ONLINE' : 'SOURCE DELAY';
        $radarObservationSubtitle = 'COMBINED TWO-SOURCE FORECAST';
        $frameLeadLabels = ['+1h', '+2h', '+3h'];
        $ecmwfSourceFrame = is_array($ecmwfRainfallNowcast['frames'][0] ?? null) ? $ecmwfRainfallNowcast['frames'][0] : [];
        $h60bSourceFrame = is_array($h60bModelNowcast['frames'][0] ?? null) ? $h60bModelNowcast['frames'][0] : [];
        // Show the ECMWF frame matching the independent H60B model's first
        // valid time, so both source panels can be compared at one forecast step.
        if ($h60bSourceFrame !== []) {
            foreach (($ecmwfRainfallNowcast['frames'] ?? []) as $candidateFrame) {
                if (is_array($candidateFrame) && (string)($candidateFrame['time'] ?? '') === (string)($h60bSourceFrame['time'] ?? '')) {
                    $ecmwfSourceFrame = $candidateFrame;
                    break;
                }
            }
        }
        $renderSourceRadarScope = static function (array $frame, string $label): string {
            $circles = '';
            foreach (($frame['rain_cells'] ?? []) as $cell) {
                if (!is_array($cell)) continue;
                $distance = is_numeric($cell['distance_km'] ?? null) ? (float)$cell['distance_km'] : INF;
                $bearing = is_numeric($cell['bearing_degrees'] ?? null) ? (float)$cell['bearing_degrees'] : null;
                $intensity = (string)($cell['intensity'] ?? '');
                if ($distance > 50.0 || $bearing === null) continue;
                $ratio = max(0.0, min(1.0, $distance / 50.0));
                $radians = deg2rad($bearing);
                $x = 160.0 + sin($radians) * 136.0 * $ratio;
                $y = 160.0 - cos($radians) * 136.0 * $ratio;
                $colour = match ($intensity) {
                    'light' => '#00E5FF', 'moderate' => '#A6FF00',
                    'heavy' => '#FF8C00', 'very_heavy' => '#FFD000',
                    'extreme' => '#FF3030', default => '#00E5FF',
                };
                $radius = match ($intensity) {
                    'light' => 4.5, 'moderate' => 5.0, 'heavy' => 5.5,
                    'very_heavy' => 6.0, 'extreme' => 6.5, default => 4.5,
                };
                $circles .= '<circle cx="' . number_format($x, 2, '.', '') . '" cy="' . number_format($y, 2, '.', '') . '" r="' . number_format($radius, 1, '.', '') . '" fill="' . $colour . '" fill-opacity=".88"><title>' . htmlspecialchars(str_replace('_', ' ', $intensity), ENT_QUOTES) . ' · ' . number_format($distance, 1) . ' km</title></circle>';
            }
            return '<svg class="rainfall-source-scope" viewBox="0 0 320 320" role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '"><circle cx="160" cy="160" r="143" fill="#0A202B" stroke="#315263" stroke-width="1.5"/><circle cx="160" cy="160" r="140" fill="#07131D"/><circle cx="160" cy="160" r="42" fill="none" stroke="#376071" stroke-dasharray="3 4"/><circle cx="160" cy="160" r="70" fill="none" stroke="#376071" stroke-dasharray="3 4"/><circle cx="160" cy="160" r="140" fill="none" stroke="#376071" stroke-dasharray="3 4"/><path d="M20 160H300 M160 20V300" stroke="#376071" stroke-opacity=".42"/>' . $circles . '<g fill="#8CB3C4" font-size="10" font-family="sans-serif"><text x="160" y="12" text-anchor="middle">N</text><text x="309" y="163" text-anchor="end">E</text><text x="160" y="316" text-anchor="middle">S</text><text x="11" y="163">W</text></g></svg>';
        };
        $sourceFrameTime = static function (array $frame) use ($dashboardTimezone): string {
            $timestamp = strtotime((string)($frame['time'] ?? ''));
            return $timestamp === false ? 'Forecast time unavailable' : (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($dashboardTimezone))->format('D H:i');
        };
        ?>
        <article class="card wind-hud-card rainfall-nowcast-card rainfall-radar-card<?= $radarInitiallyCompact ? ' is-compact' : '' ?>" data-status="<?= htmlspecialchars($nowcastStatus, ENT_QUOTES) ?>">
            <div class="wind-hud-heading rainfall-nowcast-heading">
                <div class="rainfall-radar-title">
                    <p class="label">GAUGEIQ RAIN RADAR</p>
                    <div class="wind-hud-subtitle"><?= htmlspecialchars($radarObservationSubtitle, ENT_QUOTES) ?></div>
                </div>
                <div class="rainfall-radar-status-stack">
                    <span class="rainfall-radar-system-status is-<?= htmlspecialchars($radarSystemStatus, ENT_QUOTES) ?>" role="status" aria-live="polite">
                        <i aria-hidden="true"></i><?= htmlspecialchars($radarSystemStatusLabel, ENT_QUOTES) ?>
                    </span>
                </div>
                <div class="rainfall-radar-compass-controls">
                    <div class="rainfall-radar-status-controls">
                        <button type="button" class="rainfall-radar-selector-button is-active" id="rainfallRadarScanButton" data-scan-mode="forecast" aria-pressed="false"><?= $radarCurrentFrame !== null ? 'FIRST FORECAST' : 'FORECAST WAITING' ?></button>
                        <button type="button" class="rainfall-radar-compass-button" id="rainfallRadarCompassButton" aria-pressed="false">Enable Compass</button>
                        <span id="rainfallRadarCompassStatus" role="status" aria-live="polite">North-up</span>
                    </div>
                    <div class="rainfall-radar-scan-controls">
                        <button type="button" class="rainfall-radar-selector-button" id="rainfallRadarRangeButton" data-range-km="50" aria-label="Radar display range">50 KM</button>
                    </div>
                </div>
            </div>
            <div id="rainfallRadarContent">
            <div class="rainfall-radar-layout">
                <div class="rainfall-radar-scope-wrap">
                    
                    <div class="rainfall-radar-plot">
                    <svg class="rainfall-radar-scope" viewBox="0 0 320 320" role="img" aria-label="GaugeIQ combined forecast showing only time-matched spatial agreement between projected H60B and ECMWF rain cells">
                        <defs>
                            <radialGradient id="rainfallRadarBackground"><stop offset="0%" stop-color="#102E3B"/><stop offset="100%" stop-color="#07131D"/></radialGradient>
                            <linearGradient id="rainfallRadarSweepGradient" gradientUnits="userSpaceOnUse" x1="160" y1="20" x2="280" y2="88"><stop offset="0%" stop-color="#26D9F8" stop-opacity="0.008"/><stop offset="28%" stop-color="#26D9F8" stop-opacity="0.025"/><stop offset="58%" stop-color="#26D9F8" stop-opacity="0.075"/><stop offset="82%" stop-color="#26D9F8" stop-opacity="0.145"/><stop offset="100%" stop-color="#26D9F8" stop-opacity="0.2"/></linearGradient>
                            <linearGradient id="rainfallRadarSweepLine" gradientUnits="userSpaceOnUse" x1="160" y1="160" x2="280" y2="88"><stop offset="0%" stop-color="#B8F5FF" stop-opacity="0.95"/><stop offset="62%" stop-color="#42DDF8" stop-opacity="0.28"/><stop offset="100%" stop-color="#42DDF8" stop-opacity="0.02"/></linearGradient>
                            <filter id="rainfallRadarSweepGlow" x="-30%" y="-30%" width="160%" height="160%"><feGaussianBlur stdDeviation="2.2"/></filter>
                            <clipPath id="rainfallRadarClip"><circle cx="160" cy="160" r="140"/></clipPath>
                            <filter id="rainfallRadarGlow"><feGaussianBlur stdDeviation="2.5" result="blur"/><feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge></filter>
                        </defs>
                        <circle cx="160" cy="160" r="143" fill="#0A202B" stroke="#315263" stroke-width="1.5"/>
                        <g clip-path="url(#rainfallRadarClip)">
                            <circle cx="160" cy="160" r="140" fill="url(#rainfallRadarBackground)"/>
                            <circle class="rainfall-radar-range-ring" data-ring-km="15" cx="160" cy="160" r="42" fill="none" stroke="#376071" stroke-dasharray="3 4"/>
                            <circle class="rainfall-radar-range-ring" data-ring-km="25" cx="160" cy="160" r="70" fill="none" stroke="#376071" stroke-dasharray="3 4"/>
                            <circle class="rainfall-radar-range-ring" data-ring-km="50" cx="160" cy="160" r="140" fill="none" stroke="#376071" stroke-dasharray="3 4"/>
                            <path d="M20 160H300 M160 20V300 M61 61L259 259 M259 61L61 259" stroke="#376071" stroke-opacity=".42" stroke-width="1"/>
                            <g id="rainfallRadarCompassLayer" transform="rotate(0 160 160)">
                                <g id="rainfallRadarEchoes" class="rainfall-radar-cells"><?= $radarCellMarkup ?></g>
                                <g class="rainfall-radar-sweep">
                                <path d="M160 160 L160 20 A140 140 0 0 1 280 88 Z" fill="url(#rainfallRadarSweepGradient)"/>
                                <path d="M160 160L280 88" stroke="#42DDF8" stroke-width="5" stroke-opacity="0.24" filter="url(#rainfallRadarSweepGlow)"/>
                                <path d="M160 160L280 88" stroke="url(#rainfallRadarSweepLine)" stroke-width="1.35" stroke-linecap="round"/>
                                </g>
                            </g>
                        </g>
                        <g class="rainfall-radar-labels" fill="#8CB3C4" font-size="9" font-family="sans-serif">
                            <text x="160" y="12" text-anchor="middle">N</text><text x="309" y="163" text-anchor="end">E</text><text x="160" y="316" text-anchor="middle">S</text><text x="11" y="163">W</text>
                            <text class="rainfall-radar-range-label" data-ring-km="15" x="168" y="140">15 km</text><text class="rainfall-radar-range-label" data-ring-km="25" x="168" y="94">25 km</text><text class="rainfall-radar-range-label" data-ring-km="50" x="168" y="29">50 km</text>
                        </g>
                    </svg>
                    </div>
                    <script type="application/json" id="rainfallRadarScanData"><?= json_encode(['mode' => $h60bRadarActive ? 'observed' : 'forecast', 'status' => (string)($rainfallNowcast['status'] ?? 'waiting'), 'summary' => (string)($rainfallNowcast['summary'] ?? ''), 'current' => $radarCurrentFrame, 'previous' => $nowcastFrames[1] ?? null, 'movement_trend' => (string)($rainfallNowcast['rain_footprint_trend'] ?? 'not_assessed'), 'motion' => $h60bRadarMotion], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
                    <div class="rainfall-radar-legend">
                        <span><i class="rainfall-legend-low"></i>Light</span><span><i class="rainfall-legend-mid"></i>Moderate</span><span><i class="rainfall-legend-high"></i>Heavy+</span>
                    </div>
                </div>
                <div class="rainfall-radar-readouts">
                    <div class="rainfall-radar-readout-primary">
                        <span>AGREED INTENSITY</span>
                        <strong id="rainfallRadarLocalAmount"><?= htmlspecialchars(strtoupper(str_replace('_', ' ', (string)($radarFrame['nearest_wet_intensity'] ?? '—'))), ENT_QUOTES) ?></strong>
                    </div>
                    <div class="rainfall-radar-readout-primary">
                        <span>NEAREST RAIN</span>
                        <strong id="rainfallRadarNearestDistance"><?= $radarNearestKm === null ? '—' : number_format($radarNearestKm, 0) . ' km' ?></strong>
                        <small id="rainfallRadarNearestAmount"><?= $radarNearestAmount === null || $radarNearestEcmwfAmount === null ? 'No agreed wet cells' : 'H60B ' . number_format($radarNearestAmount, 2) . ' mm/h · ECMWF ' . number_format($radarNearestEcmwfAmount, 2) . ' mm/h' ?></small>
                    </div>
                    <div class="rainfall-radar-readout-primary">
                        <span id="rainfallRadarTrendLabel">PROJECTED RAIN MOVEMENT</span>
                        <strong id="rainfallRadarTrendValue" title="<?= $radarTrend === 'closing' || $radarTrend === 'receding' || $radarTrend === 'steady' ? 'Rain movement detected' : 'Not enough data to determine rain movement' ?>" aria-label="<?= htmlspecialchars($radarTrendLabel === 'ⓘ' ? 'Not enough data to determine rain movement' : $radarTrendLabel, ENT_QUOTES) ?>"><?= htmlspecialchars($radarTrendLabel, ENT_QUOTES) ?></strong>
                        <small id="rainfallRadarConfidence">H60B TRACK · <?= strtoupper((string)($h60bRadarMotion['confidence'] ?? 'low')) ?> CONFIDENCE · <?= (int)($h60bRadarMotion['observations'] ?? 0) ?> OBSERVATIONS</small>
                    </div>
                </div>
                <p class="rainfall-radar-empty" id="rainfallRadarEmpty"<?= $radarCells !== [] ? ' hidden' : '' ?>><?= htmlspecialchars($radarEmptyMessage, ENT_QUOTES) ?></p>
            <?php if ($showForecastScan): ?>
            <div class="rainfall-radar-timeline">
                <div class="rainfall-radar-section-label"><strong>FORECAST SCAN</strong><span>LOCAL TIME</span></div>
                <?php foreach ($nowcastFrames as $frameIndex => $nowcastFrame):
                    $frameTimestamp = strtotime((string)($nowcastFrame['time'] ?? ''));
                    if ($frameTimestamp === false) continue;
                    $localAmount = is_numeric($nowcastFrame['local_precipitation_mm_per_hour'] ?? $nowcastFrame['local_precipitation_mm'] ?? null) ? max(0.0, (float)($nowcastFrame['local_precipitation_mm_per_hour'] ?? $nowcastFrame['local_precipitation_mm'])) : 0.0;
                    if ($localAmount < 0.2) $localAmount = 0.0;
                    $barWidth = min(100.0, ($localAmount / 10.0) * 100.0);
                    $leadLabel = $frameLeadLabels[$frameIndex] ?? ('+' . (3 * ($frameIndex + 1)) . 'h');
                ?>
                    <div class="rainfall-radar-time-step">
                        <div class="rainfall-radar-time-heading"><strong><?= htmlspecialchars($leadLabel, ENT_QUOTES) ?></strong><span><?= htmlspecialchars((new DateTimeImmutable('@' . $frameTimestamp))->setTimezone(new DateTimeZone($dashboardTimezone))->format('H:i'), ENT_QUOTES) ?></span></div>
                        <div class="rainfall-radar-bar"><span style="width:<?= number_format($barWidth, 1, '.', '') ?>%"></span></div>
                        <div class="rainfall-radar-amount"><strong><?= number_format($localAmount, 2) ?> <?= htmlspecialchars($rainfallDisplayUnit, ENT_QUOTES) ?></strong><small>At your location</small></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            </div>
            <?php if ($radarHasRainForecast): ?>
            <div class="rainfall-radar-consistency">
                <span class="rainfall-radar-consistency-dot" data-consistency="<?= htmlspecialchars($consistency, ENT_QUOTES) ?>"></span>
                <div><strong>Forecast consistency · <?= htmlspecialchars($consistencyLabel, ENT_QUOTES) ?></strong><small>How the rain signal changes between the 3-hour forecast steps — not a probability.</small></div>
            </div>
            <?php endif; ?>
            <p class="rainfall-nowcast-footnote">
                <?= $nowcastUpdatedAt !== false ? 'ASSESSMENT ' . htmlspecialchars((new DateTimeImmutable('@' . $nowcastUpdatedAt))->setTimezone(new DateTimeZone($dashboardTimezone))->format('H:i'), ENT_QUOTES) . ' · ' : '' ?>
                ECMWF forecast + GaugeIQ-projected H60B · same-time spatial overlap only · no recorded-rain vote
            </p>
            </div>
            <div class="mth-footer radar-card-footer"><span>G-IQ // RADAR-01</span><button type="button" class="mth-compact-toggle radar-compact-toggle" id="radarCompactToggle" aria-expanded="<?= $radarInitiallyCompact ? 'false' : 'true' ?>" aria-controls="rainfallRadarContent" aria-label="<?= $radarInitiallyCompact ? 'Maximise rainfall radar' : 'Minimise rainfall radar' ?>" title="<?= $radarInitiallyCompact ? 'Maximise rainfall radar' : 'Minimise rainfall radar' ?>"><?= $radarInitiallyCompact ? '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 10l5-5 5 5"/></svg>' : '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg>' ?></button><span>RAINFALL RADAR</span></div>
        </article>
        <section class="rainfall-independent-predictions" aria-labelledby="rainfallIndependentTitle">
            <header class="rainfall-independent-heading">
                <div><p class="label" id="rainfallIndependentTitle">INDEPENDENT SOURCE PREDICTIONS</p><span>Each source shown separately · aligned to the 3-hour forecast steps</span></div>
            </header>
            <div class="rainfall-source-prediction-grid">
                <article class="card rainfall-source-prediction-card" data-source="ecmwf">
                    <header><div><p class="label">ECMWF IFS</p><span>INDEPENDENT NUMERICAL FORECAST</span></div><strong class="rainfall-source-state"><?= $ecmwfSourceFrame !== [] ? 'FORECAST' : 'WAITING' ?></strong></header>
                    <div class="rainfall-source-prediction-layout">
                        <div class="rainfall-source-map"><?= $renderSourceRadarScope($ecmwfSourceFrame, 'Independent ECMWF forecast rain footprint') ?></div>
                        <div class="rainfall-source-readouts">
                            <div><span>VALID TIME</span><strong><?= htmlspecialchars($sourceFrameTime($ecmwfSourceFrame), ENT_QUOTES) ?></strong></div>
                            <div><span>NEAREST RAIN</span><strong><?= is_numeric($ecmwfSourceFrame['nearest_rain_km'] ?? null) ? number_format((float)$ecmwfSourceFrame['nearest_rain_km'], 0) . ' km' : '—' ?></strong></div>
                            <div><span>WET CELLS</span><strong><?= count($ecmwfSourceFrame['rain_cells'] ?? []) ?></strong></div>
                            <div><span>NEAREST RATE</span><strong><?= is_numeric($ecmwfSourceFrame['nearest_rain_precipitation_mm_per_hour'] ?? null) ? number_format((float)$ecmwfSourceFrame['nearest_rain_precipitation_mm_per_hour'], 2) . ' mm/h' : '—' ?></strong></div>
                        </div>
                    </div>
                    <p class="rainfall-source-note">ECMWF forecast shown independently at the same valid time as the H60B model panel.</p>
                </article>
                <article class="card rainfall-source-prediction-card" data-source="h60b-model">
                    <header><div><p class="label">EUMETSAT H60B</p><span>GAUGEIQ MODELLED PROJECTION</span></div><strong class="rainfall-source-state"><?= $h60bSourceFrame !== [] ? 'MODELLED' : 'WAITING' ?></strong></header>
                    <div class="rainfall-source-prediction-layout">
                        <div class="rainfall-source-map"><?= $renderSourceRadarScope($h60bSourceFrame, 'GaugeIQ modelled H60B projected rain footprint') ?></div>
                        <div class="rainfall-source-readouts">
                            <div><span>VALID TIME</span><strong><?= htmlspecialchars($sourceFrameTime($h60bSourceFrame), ENT_QUOTES) ?></strong></div>
                            <div><span>NEAREST RAIN</span><strong><?= is_numeric($h60bSourceFrame['nearest_rain_km'] ?? null) ? number_format((float)$h60bSourceFrame['nearest_rain_km'], 0) . ' km' : '—' ?></strong></div>
                            <div><span>PROJECTED CELLS</span><strong><?= count($h60bSourceFrame['rain_cells'] ?? []) ?></strong></div>
                            <div><span>NEAREST H60B RATE</span><strong><?= is_numeric($h60bSourceFrame['nearest_rain_precipitation_mm_per_hour'] ?? null) ? number_format((float)$h60bSourceFrame['nearest_rain_precipitation_mm_per_hour'], 2) . ' mm/h' : '—' ?></strong></div>
                        </div>
                    </div>
                    <p class="rainfall-source-note"><?= htmlspecialchars((string)($h60bModelNowcast['note'] ?? 'GaugeIQ projection of native H60B observations at the ECMWF 3-hour valid-time steps, across a 6-hour forecast horizon.'), ENT_QUOTES) ?></p>
                </article>
            </div>
        </section>
    <?php endif; ?>

    <section id="weatherMapView" class="weather-map-dashboard-card card gaugeiq-dashboard-card-shell" aria-labelledby="interactiveWeatherMapsTitle">
        <header class="gaugeiq-weather-map-toolbar">
            <div class="gaugeiq-weather-map-heading">
                <span class="gaugeiq-weather-map-kicker">G-IQ // METEOROLOGY</span>
                <strong id="interactiveWeatherMapsTitle">Satellite View</strong>
                <span class="gaugeiq-weather-map-subtitle">LIVE OBSERVATION</span>
            </div>
            <div class="gaugeiq-weather-map-server-status is-loading" id="map-server-status" role="status" aria-live="polite">LOADING…</div>
            <div class="gaugeiq-weather-map-controls">
                <button type="button" class="gaugeiq-weather-map-action gaugeiq-lightning-toggle" id="weatherMapLightningToggle" aria-pressed="false" aria-label="Show observed lightning detections">⚡ LIGHTNING <span class="gaugeiq-lightning-toggle-state">OFF</span></button>
                <span class="gaugeiq-lightning-health is-checking" id="weatherMapLightningHealth" role="status" aria-live="polite">FEED · CHECKING</span>
            </div>
        </header>
        <div class="weather-map-prefetch-strip data-usage-footer weather-map-frame-info" data-usage-section="weather-map"><span id="weatherMapFeedDelay">FEED DELAY · —</span><span id="weatherMapMode">MODE · —</span><span id="weatherMapDisplayedFrame">FRAME · —</span></div>
        <div id="map" class="gaugeiq-weather-map-canvas"
             data-latitude="<?= htmlspecialchars($dashboardLatitude, ENT_QUOTES, 'UTF-8') ?>"
             data-longitude="<?= htmlspecialchars($dashboardLongitude, ENT_QUOTES, 'UTF-8') ?>"
             data-location-name="<?= htmlspecialchars($locationName, ENT_QUOTES, 'UTF-8') ?>"
             data-location-id="<?= $locationId ?>">
        </div>
        <div class="weather-map-prefetch-strip data-usage-footer" id="weatherMapPrefetchStrip" role="status" aria-live="polite"><span id="weatherMapPrefetchTiles">Tiles: —/—</span><span id="weatherMapPrefetchLabel">Data: —</span></div>
    </section>

    <section class="weather-map-credits-card weather-map-layer-guide-card" aria-labelledby="weatherMapLayersTitle">
        <div class="weather-map-credits-heading">
            <span class="weather-map-credits-kicker">SATELLITE OBSERVATION GUIDE</span>
            <h2 class="weather-map-credits-title" id="weatherMapLayersTitle">Understanding the Layers</h2>
        </div>
        <div class="weather-map-credits-content" id="weatherMapLayersContent">
            <div class="weather-map-inline-attribution">
                <p><strong>Cloud layer</strong><br>Shows observed cloud cover captured by the Meteosat satellite. It is an image of atmospheric conditions as detected at the observation time, not a forecast of where clouds will move.</p>
                <p><strong>Precipitation layer</strong><br>Shows satellite-derived precipitation estimates. The H60B product uses measurements from the satellite's sensors and a retrieval algorithm to estimate rainfall rate. It is not a direct rain-gauge measurement, and estimates can be uncertain—especially over coastlines, beneath thick cloud, or where the product quality is low.</p>
                <p><strong>How the satellite view works</strong><br>GaugeIQ retrieves available observation imagery, prepares map tiles for the selected area and displays the timestamped frames in sequence. Each frame represents a real observation; missing observations are not interpolated. Feed delay can occur while the satellite product is processed and published. Cloud appearance and estimated precipitation are separate products and should not be interpreted as the same measurement.</p>
                <p><strong>Reading the rainfall estimate</strong><br>Precipitation colours represent estimated intensity, not guaranteed rainfall at the ground. Compare the layer with local recorded rainfall and forecast guidance before drawing conclusions. A single pixel or frame is not enough to confirm rainfall at a location.</p>
            </div>
        </div>
        <footer class="mth-footer radar-card-footer">
            <span>G-IQ // SAT-01</span>
            <button type="button" class="mth-compact-toggle radar-compact-toggle" id="weatherMapLayersToggle" aria-expanded="true" aria-controls="weatherMapLayersContent" aria-label="Minimise Understanding the Layers" title="Minimise Understanding the Layers"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button>
            <span>OBSERVATION GUIDE</span>
        </footer>
    </section>





    



    <div id="moonTideHud" class="moon-tide-cards-wrap" style="display: contents;"
        data-latitude="<?= htmlspecialchars($dashboardLatitude, ENT_QUOTES, 'UTF-8') ?>"
        data-longitude="<?= htmlspecialchars($dashboardLongitude, ENT_QUOTES, 'UTF-8') ?>"
        data-timezone="<?= htmlspecialchars($dashboardTimezone, ENT_QUOTES, 'UTF-8') ?>"
        data-location-name="<?= htmlspecialchars($locationName, ENT_QUOTES, 'UTF-8') ?>"
        data-location-id="<?= (int)$locationId ?>">
        <section class="moon-tide-hud-card card gaugeiq-dashboard-card-shell" id="moonHudCard" aria-labelledby="moonTideTitle">
        <div class="mth-header">
            <div><p class="mth-kicker">LUNAR TELEMETRY</p><h2 id="moonTideTitle">MOON</h2><p class="mth-subtitle">LUNAR TELEMETRY <span>·</span> <span data-mth-location><?= htmlspecialchars($locationName, ENT_QUOTES, 'UTF-8') ?></span></p></div>
            <span class="gaugeiq-weather-map-server-status is-online">ONLINE</span>
        </div>
        <div id="moonCardContent">
        <div class="mth-section mth-lunar">
            <div class="mth-section-head"><span class="mth-index">01</span><div><strong>LUNAR TRACKING</strong><small>PHASE / ILLUMINATION / CYCLE</small></div><span class="mth-section-state">LIVE CALC</span></div>
            <div class="mth-lunar-grid">
                <div class="mth-moon-instrument"><div class="mth-moon-reticle"><span class="mth-reticle-tick"></span><div class="mth-moon-disc" id="mthMoonDisc"></div><span class="mth-reticle-cross"></span></div><div class="mth-moon-caption" id="mthPhaseName">CALCULATING PHASE</div></div>
                <div class="mth-lunar-readouts">
                    <div><small>ILLUMINATION</small><strong id="mthIllumination">—</strong></div>
                    <div><small>LUNAR AGE</small><strong id="mthLunarAge">—</strong></div>
                    <div><small>MOON DISTANCE · EST.</small><strong id="mthMoonDistance">—</strong></div>
                    <div><small>NEXT FULL MOON</small><strong id="mthNextFull">—</strong></div>
                </div>
            </div>
        </div>
        <div class="mth-section mth-solar">
            <div class="mth-section-head"><span class="mth-index">03</span><div><strong>SOLAR WINDOW</strong><small>LOCAL HORIZON / DAYLIGHT CYCLE</small></div><span class="mth-section-state">LOCATION BASED</span></div>
            <div class="mth-solar-readouts"><div><small>SUNRISE</small><strong id="mthSunrise">—</strong></div><div><small>SOLAR NOON</small><strong id="mthSolarNoon">—</strong></div><div><small>SUNSET</small><strong id="mthSunset">—</strong></div><div><small>DAYLIGHT</small><strong id="mthDaylight">—</strong></div></div>
        </div>
        <div class="mth-section mth-orbit">
            <div class="mth-section-head"><span class="mth-index">04</span><div><strong>EARTH–MOON TRACKER</strong><small>EARTH-CENTRED POSITIONS</small></div><span class="mth-section-state" id="mthOrbitState">LIVE MODEL</span></div>
            <div class="mth-tracker-readouts">
                <div><small>MOON RANGE</small><strong id="mthOrbitDistance">—</strong></div>
                <div><small>ORBIT POSITION</small><strong id="mthOrbitPosition">—</strong></div>
                <div><small>LOCATION</small><strong id="mthOrbitLocation">—</strong></div>
            </div>
            <div class="mth-orbit-display mth-tracker-display" style="position:relative;">
                <svg class="mth-lunar-orbit-guide" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true"><path d="" /></svg>
                <canvas id="mthTracker3D" class="mth-tracker-3d" role="img" aria-label="Three-dimensional Earth-centred view showing the Sun, Moon and selected location at the chosen time"></canvas>
                <p class="mth-note" style="position:absolute;left:12px;right:12px;bottom:12px;margin:0;text-align:center;z-index:4;pointer-events:none;">Earth stays centred while the camera follows your location. Sun and Moon directions use calculated celestial coordinates; orbital distances are visually compressed and are not to scale.</p>
            </div>
            <div class="mth-time-control">
                <div class="mth-time-heading"><strong>TIME POSITION SIMULATOR</strong><span id="mthOrbitTime">NOW</span></div>
                <input id="mthTimeScrubber" type="range" min="-12" max="12" step="0.25" value="0" aria-label="Preview Earth and Moon positions from 12 hours ago to 12 hours ahead">
                <div class="mth-time-labels"><span>−12 HOURS</span><span>NOW</span><span>+12 HOURS</span></div>
            </div>
        </div>
        </div>
        <div class="mth-footer moon-card-footer"><span>G-IQ // MOON-01</span><button type="button" class="mth-compact-toggle moon-compact-toggle" id="moonCompactToggle" aria-expanded="true" aria-controls="moonCardContent" aria-label="Minimise moon card" title="Minimise moon card"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button><span>LUNAR DATA</span></div>
    </section>

    <section class="moon-tide-hud-card card" id="tideHud" aria-labelledby="tideHudTitle"
        data-latitude="<?= htmlspecialchars($dashboardLatitude, ENT_QUOTES, 'UTF-8') ?>"
        data-longitude="<?= htmlspecialchars($dashboardLongitude, ENT_QUOTES, 'UTF-8') ?>"
        data-timezone="<?= htmlspecialchars($dashboardTimezone, ENT_QUOTES, 'UTF-8') ?>"
        data-location-name="<?= htmlspecialchars($locationName, ENT_QUOTES, 'UTF-8') ?>"
        data-location-id="<?= (int)$locationId ?>">
        <div class="mth-header">
            <div><p class="mth-kicker">COASTAL TELEMETRY</p><h2 id="tideHudTitle">TIDE</h2><p class="mth-subtitle">LOCAL TIDE MONITOR <span>·</span> <span data-mth-location><?= htmlspecialchars($locationName, ENT_QUOTES, 'UTF-8') ?></span></p></div>
            <span class="gaugeiq-weather-map-server-status is-online">ONLINE</span>
        </div>
        <div id="tideCardContent">
        <div class="mth-section mth-tides">
            <div class="mth-section-head"><span class="mth-index">02</span><div><strong>LOCAL TIDE MONITOR</strong><small>COASTAL STATION HARMONICS</small></div><span class="mth-section-state mth-state-pending">DATA LINK PENDING</span></div>
            <div class="mth-tide-events"><div><small>NEXT HIGH WATER</small><strong id="mthNextHigh">—</strong><span id="mthNextHighTime">—</span></div><div><small>NEXT LOW WATER</small><strong id="mthNextLow">—</strong><span id="mthNextLowTime">—</span></div></div>
        </div>
        <div class="mth-section mth-tide-graph-section">
    
            <div class="mth-graph-readout">
                <div class="mth-graph-current"><small>CURRENT HEIGHT</small><strong id="mthGraphCurrent">—</strong><span id="mthGraphTrend">WAITING FOR STATION DATA</span></div>
                <div class="mth-graph-window"><small>SEA TEMPERATURE</small><strong id="mthSeaTemperature">— °C</strong><span id="mthSeaTemperatureStatus">MARINE MODEL · WAITING FOR DATA</span></div>
            </div>
            <div class="mth-tide-graph-wrap" id="mthTideGraphWrap">
                <div class="mth-graph-loading" id="mthGraphMessage" role="status">Waiting for verified local tide-station predictions…</div>
                <svg class="mth-tide-graph" id="mthTideGraph" viewBox="0 0 720 246" role="img" aria-label="24-hour local tide-height prediction graph" hidden></svg>
            </div>
            <div class="mth-graph-legend"><span><i class="mth-legend-curve"></i> PREDICTED WATER LEVEL</span><span><i class="mth-legend-now"></i> CURRENT TIME</span><span><i class="mth-legend-extreme"></i> HIGH / LOW WATER</span></div>
            <div class="mth-graph-source"><span id="mthGraphStation">NO VERIFIED STATION DATA</span><strong id="mthGraphDistance">PREDICTION OFFLINE</strong></div>
            <p class="mth-note">Harmonic station prediction in metres relative to the station’s chart datum. Actual water levels can differ due to wind, atmospheric pressure, waves and storm surge. Not for navigation.</p>
            
        </div>
        <section class="wave-buoy-card wave-buoy-embedded" id="waveBuoyScene" aria-labelledby="waveBuoyTitle">
        <div class="wave-buoy-heading">
        <div>
        <p class="wave-buoy-kicker">COASTAL OCEAN VISUALISATION</p>
        <h2 id="waveBuoyTitle">WAVE BUOY</h2>
        <p class="wave-buoy-subtitle">NAHOON BEACH <span>·</span> EAST LONDON</p>
        </div>
        <span class="wave-buoy-status" data-wave-status>MODEL CONNECTING</span>
        </div>
        <div class="wave-buoy-viewport" aria-label="Interactive 3D ocean driven by Nahoon Beach marine model wave conditions. Drag to rotate the view and pinch to zoom.">
        <canvas aria-hidden="true"></canvas>
        <span class="wave-buoy-overlay">CONNECTING TO NAHOON MARINE MODEL</span>
        </div>
        <div class="wave-buoy-controls">
        <p class="wave-buoy-hint">Drag to rotate · Pinch or scroll to zoom</p>
        <button class="wave-buoy-reset" type="button" data-wave-reset>Reset view</button>
        </div>
        <p class="wave-buoy-footnote">WAVE MOTION DRIVEN BY OPEN-METEO MARINE MODEL DATA · NOT LIVE PHYSICAL BUOY MEASUREMENTS</p>
        </section>
        </div>
        <div class="mth-footer tide-card-footer"><span>G-IQ // TIDE-01</span><button type="button" class="mth-compact-toggle tide-compact-toggle" id="tideCompactToggle" aria-expanded="true" aria-controls="tideCardContent" aria-label="Minimise tide card" title="Minimise tide card"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button><span>COASTAL PREDICTION</span></div>
    </section>
    </div>






    <section class="card weather-change-card wind-hud-card mth-hud-card" aria-labelledby="weatherChangeTitle">
        <div class="mth-header">
            <div>
                <p class="mth-kicker">ATMOSPHERIC TELEMETRY</p>
                <h2 id="weatherChangeTitle">VOLATILITY INDEX</h2>
                <p class="mth-subtitle">ENVIRONMENTAL MONITORING SYSTEM</p>
            </div>
            <span class="mth-live"><i></i> ONLINE</span>
        </div>
        <div id="wviCardContent" class="wvi-card-content">
        <div class="mth-section">
            <div class="mth-section-head"><span class="mth-index">01</span><div><strong>VOLATILITY SCORE</strong><small>CUMULATIVE MOVEMENT / 3H</small></div><span class="mth-section-state">LIVE CALC</span></div>
            <div class="weather-change-metrics">
                <div class="weather-change-score" id="weatherChangeScore" aria-label="Weather Volatility Index score">—</div>
                <div class="weather-change-level" id="weatherChangeLevel" role="img" aria-label="WVI level">
                    <span></span><span></span><span></span><span></span><span></span>
                    <span></span><span></span><span></span><span></span><span></span>
                </div>
            </div>
        </div>
        <div class="mth-section">
            <div class="mth-section-head"><span class="mth-index">02</span><div><strong>VOLATILITY ANALYSIS</strong><small>CONTRIBUTING WEATHER SIGNALS</small></div></div>
            <div class="weather-change-reasons mth-reasons" id="weatherChangeReasons" aria-live="polite">
                <div class="weather-change-summary" id="weatherChangeSummary">Analysing recent conditions…</div>
            </div>
            <details class="algorithm-details mth-algorithm-details">
                <summary>HOW THE WVI IS CALCULATED</summary>
                <p>GaugeIQ measures cumulative movement in up to nine weather signals over the latest three hours. It adds the absolute movement between consecutive observations, so repeated changes and reversals count even when the first and last readings are similar. Each available signal is compared with its configured three-hour trigger; signals below their trigger have zero severity. Above-trigger severity is scaled to its configured full-severity level, then combined using the signal weights and normalised across signals with valid readings to produce a score from 0 to 10. The contributing list shows only signals above their trigger, with the amount above that trigger. The local baseline compares the current score with previous comparable three-hour windows and does not form part of the WVI score.</p>
            </details>
        </div>
        </div>
        <div class="mth-footer"><span>GQ // WVI-01</span><button type="button" class="mth-compact-toggle" id="wviCompactToggle" aria-expanded="true" aria-controls="wviCardContent" aria-label="Minimise Weather Volatility Index section" title="Minimise Weather Volatility Index section"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button><span>ATMOSPHERIC MONITORING</span></div>
    </section>

    <section class="card conditions-trend-card mth-hud-card" aria-labelledby="conditionsTrendTitle">
        <div class="mth-header">
            <div>
                <p class="mth-kicker">ATMOSPHERIC TELEMETRY</p>
                <h2 id="conditionsTrendTitle">CONDITIONS TREND</h2>
                <p class="mth-subtitle">LOCAL WEATHER MOVEMENT <span>·</span> DIRECTIONAL ANALYSIS</p>
            </div>
            <span class="mth-live"><i></i> ONLINE</span>
        </div>
        <div id="conditionsTrendCardContent">
        <div class="mth-section">
            <div class="mth-section-head"><span class="mth-index">01</span><div><strong>CONDITION ASSESSMENT</strong><small>CURRENT DIRECTION / SIX-HOUR WINDOW</small></div><span class="mth-section-state">LIVE DATA</span></div>
            <div class="conditions-trend-result mth-trend-result">
                <div class="conditions-trend-score" id="conditionsTrendIcon" role="img" aria-label="Conditions trend unavailable">→</div>
                
            </div>
        </div>
        <div class="mth-section">
            <div class="mth-section-head"><span class="mth-index">02</span><div><strong>WEATHER SIGNALS</strong><small>FACTORS AFFECTING THE TREND</small></div></div>
            <button type="button" class="secondary weather-change-reasons-toggle info-icon-button mth-more-toggle" id="conditionsTrendReasonsToggle" aria-label="Show conditions trend reasons" title="More information" aria-controls="conditionsTrendReasons" aria-expanded="false">
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <circle cx="12" cy="12" r="9"></circle>
                    <path d="M12 10.5v6"></path>
                    <circle cx="12" cy="7.5" r=".8" class="info-icon-dot"></circle>
                </svg>
                <span id="conditionsTrendReasonsButtonLabel">MORE INFO</span>
            </button>
            <div class="conditions-trend-reasons mth-reasons" id="conditionsTrendReasons" aria-live="polite" hidden>
                <p class="conditions-trend-summary" id="conditionsTrendSummary"></p>
                <div id="conditionsTrendReasonItems"></div>
            </div>
            <details class="algorithm-details mth-algorithm-details">
                <summary>HOW THE CONDITIONS TREND IS CLASSIFIED</summary>
                <p>This is a separate directional assessment, not the Weather Volatility Index (WVI).</p>
                <p>Falling pressure, developing rain, strengthening wind, increasing cloud cover and more severe weather codes support a Worsening classification. The opposite signals can support Improving. The combined directional score must reach ±2 to classify a trend; otherwise the result is Steady/no clear trend.</p>
            </details>
        </div>
        </div>
        <div class="mth-footer"><span>G-IQ // CT-01</span><button type="button" class="mth-compact-toggle" id="conditionsTrendCompactToggle" aria-expanded="true" aria-controls="conditionsTrendCardContent" aria-label="Minimise Conditions Trend content" title="Minimise Conditions Trend content"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button><span>ATMOSPHERIC MONITORING</span></div>
    </section>

    <section class="card history-card gaugeiq-dashboard-card-shell" data-history-timezone="<?= htmlspecialchars($dashboardTimezone, ENT_QUOTES) ?>">
        <button type="button" class="history-toggle mth-header" id="historyToggle" aria-expanded="false" aria-controls="historyContent">
            <span class="history-heading">
                <p class="mth-kicker">WEATHER HISTORY</p>
                <h2 class="history-title" id="historyTitle">Last 24 hours</h2>
                <p id="historyStatus" class="mth-subtitle">Press to view historical graphs</p>
            </span>
            <span class="history-toggle-indicator" aria-hidden="true">+</span>
        </button>
        <div id="historyContent" hidden>
            <div class="history-range" role="group" aria-label="History range">
                <button type="button" class="history-range-button" data-hours="6">6h</button>
                <button type="button" class="history-range-button active" data-hours="24">24h</button>
                <button type="button" class="history-range-button" data-hours="48">48h</button>
                <button type="button" class="history-range-button" data-hours="168">7d</button>
                <button type="button" class="history-range-button" data-hours="720">30d</button>
            </div>
            <div class="chart-block"><h3>Pressure</h3><canvas id="pressureChart" height="220"></canvas></div>
            <div class="chart-block"><h3>Humidity</h3><canvas id="humidityChart" height="220"></canvas></div>
            <div class="chart-block"><h3>Wind speed</h3><canvas id="windChart" height="220"></canvas></div>
        </div>
    </section>

    <dialog id="notificationRepairDialog" class="notification-repair-dialog" aria-labelledby="notificationRepairTitle">
        <div class="notification-repair-content">
            <button id="notificationRepairClose" class="notification-repair-close" type="button" aria-label="Close">×</button>
            <p class="eyebrow">GAUGЕIQ NOTIFICATIONS</p>
            <h2 id="notificationRepairTitle">Notification connection needs repair</h2>
            <p>Your device still allows GaugeIQ notifications, but its saved connection no longer matches GaugeIQ's current push credentials. Weather alerts may not reach this device until the connection is repaired.</p>
            <p>Repairing will replace this device's old push subscription. It will not change your notification permission or affect other devices.</p>
            <p id="notificationRepairError" class="notification-repair-error" role="alert" hidden></p>
            <button id="notificationRepairButton" type="button">Repair connection</button>
        </div>
    </dialog>
    <section class="weather-map-credits-card" aria-labelledby="weatherMapCreditsTitle">
        <div class="weather-map-credits-heading">
            <span class="weather-map-credits-kicker">TRANSPARENCY &amp; SOURCES</span>
            <h2 class="weather-map-credits-title" id="weatherMapCreditsTitle">Credits &amp; Data Sources</h2>
        </div>
        <div class="weather-map-credits-content" id="weatherMapCreditsContent">
            <div class="weather-map-inline-attribution" aria-label="Map, satellite and coastal data attribution">
                <p><strong>Map imagery</strong><br><a href="https://cloudless.eox.at/" target="_blank" rel="noopener noreferrer">EOxCloudless by EOX IT Services GmbH</a> — contains modified Copernicus Sentinel data (2016–2017).</p>
                <p><strong>Satellite observations</strong><br>Contains modified EUMETSAT Meteosat data (2026). <a href="https://www.eumetsat.int/" target="_blank" rel="noopener noreferrer">EUMETSAT</a>.</p>
                <p><strong>Tide predictions</strong><br><span id="mthTideAttribution" class="tide-source-attribution">Attribution supplied with the selected tide-station data.</span></p>
                <p><strong>Slack-water information</strong><br>Slack-water timing and related coastal information are provided by Slackwater.</p>
            </div>
        </div>
        <footer class="mth-footer radar-card-footer">
            <span>G-IQ // DATA-01</span>
            <button type="button" class="mth-compact-toggle radar-compact-toggle" id="weatherMapCreditsToggle" aria-expanded="true" aria-controls="weatherMapCreditsContent" aria-label="Minimise Credits &amp; Data Sources" title="Minimise Credits &amp; Data Sources"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M3 6l5 5 5-5"/></svg></button>
            <span>DATA TRANSPARENCY</span>
        </footer>
    </section>
    <p id="status" class="status"></p>
</main>
<?php
try { $historyTimezone = new DateTimeZone($dashboardTimezone); } catch (Throwable) { $historyTimezone = new DateTimeZone('UTC'); }
$historyNow = new DateTimeImmutable('now', $historyTimezone);
// Keep a rolling one-month archive window, ending yesterday in the
// selected location's timezone. The end date is inclusive.
$historyAutoStart = $historyNow->modify('-1 month')->format('Y-m-d');
$historyAutoEnd = (new DateTimeImmutable('yesterday', $historyTimezone))->format('Y-m-d');
$historyCountSql = "SELECT COUNT(DISTINCT observed_at) FROM gaugeiq_pressure_readings WHERE location_id = ? AND source = ? AND observed_at >= ? AND observed_at <= ?";
$historyCountParams = [$locationId, 'Open-Meteo Historical Weather', $historyAutoStart . 'T00:00', $historyAutoEnd . 'T23:59'];
$historyLatestSql = "SELECT MAX(observed_at) FROM gaugeiq_pressure_readings WHERE location_id = ? AND source = ? AND observed_at >= ? AND observed_at <= ?";
$historyLatestParams = [$locationId, 'Open-Meteo Historical Weather', $historyAutoStart . 'T00:00', $historyAutoEnd . 'T23:59'];
if ($activeLocationChangedAt !== '') {
    $historyCountSql .= ' AND created_at >= ?';
    $historyCountParams[] = $activeLocationChangedAt;
    $historyLatestSql .= ' AND created_at >= ?';
    $historyLatestParams[] = $activeLocationChangedAt;
}
$historyWeatherCountStmt = $pdo->prepare($historyCountSql);
$historyWeatherCountStmt->execute($historyCountParams);
$historyWeatherCount = (int)$historyWeatherCountStmt->fetchColumn();
$historyWeatherLatestStmt = $pdo->prepare($historyLatestSql);
$historyWeatherLatestStmt->execute($historyLatestParams);
$historyWeatherLatest = (string)($historyWeatherLatestStmt->fetchColumn() ?: '');
?>
<div id="historicalDatasetStatus"
     hidden
     data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>"
     data-location-id="<?= $locationId ?>"
     data-start="<?= htmlspecialchars($historyAutoStart, ENT_QUOTES) ?>"
     data-end="<?= htmlspecialchars($historyAutoEnd, ENT_QUOTES) ?>"
     data-weather-count="<?= $historyWeatherCount ?>"
     data-weather-latest="<?= htmlspecialchars($historyWeatherLatest, ENT_QUOTES) ?>"
     data-latitude="<?= htmlspecialchars($dashboardLatitude, ENT_QUOTES) ?>"
     data-longitude="<?= htmlspecialchars($dashboardLongitude, ENT_QUOTES) ?>"></div>
<script src="js/local-weather.js?v=20261009-location-refresh"></script>
<script defer src="js/location-compass.js?v=20261218-location-permission"></script>
<script src="js/openmeteo-history.js?v=20261111-location-history"></script>
<script src="js/loading-screen.js?v=20261029-loading-screen-restored"></script>
<script src="js/app.js?v=20261218-theme-aware-weather-icons"></script>
<script src="js/admin-interactions.js?v=20261116-hud-feedback"></script>
<script src="js/moon-tide-hud.js?v=20261219-optional-dom-guards"></script>
<script src="js/data-usage.js?v=20261213-whole-page-usage"></script>
<script type="module" src="js/wave-buoy.js?v=20261210-buoy-dynamics"></script>
</body>
</html>