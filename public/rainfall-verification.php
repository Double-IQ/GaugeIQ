<?php
declare(strict_types=1);

require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/Schema.php';
require __DIR__ . '/../app/AdminAuth.php';

$config = require __DIR__ . '/../config/local.php';
date_default_timezone_set('Africa/Johannesburg');
AdminAuth::requireLogin();

$pdo = (new Database($config))->pdo();
migrateDatabase($pdo);

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$date = trim((string)($_GET['date'] ?? '2026-12-05'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $date = '2026-12-05';
}
$timezone = new DateTimeZone('Africa/Johannesburg');
$windowStart = new DateTimeImmutable($date . ' 11:45:00', $timezone);
$windowEnd = new DateTimeImmutable($date . ' 17:45:00', $timezone);
$dayStart = $date . ' 00:00:00';
$nextDay = $windowStart->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

$locationName = (string)($config['pressure']['location_name'] ?? 'GaugeIQ location');
$coordinateStmt = $pdo->prepare("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('active_location_name','active_location_latitude','active_location_longitude')");
$coordinateStmt->execute();
$locationSettings = [];
foreach ($coordinateStmt->fetchAll(PDO::FETCH_ASSOC) as $setting) {
    $locationSettings[(string)$setting['key']] = (string)$setting['value'];
}
$locationName = $locationSettings['active_location_name'] ?? $locationName;
$latitude = $locationSettings['active_location_latitude'] ?? (string)($config['pressure']['latitude'] ?? '');
$longitude = $locationSettings['active_location_longitude'] ?? (string)($config['pressure']['longitude'] ?? '');

$readingStmt = $pdo->prepare(
    "SELECT observed_at, created_at, rainfall_mm, source, temperature_c, humidity_percent, weather_code
     FROM gaugeiq_pressure_readings
     WHERE location_id = 1 AND observed_at >= ? AND observed_at < ?
     ORDER BY observed_at ASC, id ASC"
);
$readingStmt->execute([$dayStart, $nextDay]);
$readings = [];
foreach ($readingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    try {
        $observed = new DateTimeImmutable((string)$row['observed_at'], $timezone);
    } catch (Throwable) {
        continue;
    }
    if ($observed < $windowStart || $observed > $windowEnd) {
        continue;
    }
    $row['_local_time'] = $observed->format('H:i');
    $readings[] = $row;
}

$forecastStmt = $pdo->prepare(
    "SELECT forecast_at, precipitation_probability_percent, precipitation_mm, rain_mm, source, created_at
     FROM gaugeiq_rain_forecasts
     WHERE location_id = 1 AND forecast_at >= ? AND forecast_at < ?
     ORDER BY forecast_at ASC, id ASC"
);
$forecastStmt->execute([$dayStart, $nextDay]);
$forecasts = [];
foreach ($forecastStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    try {
        $forecastTime = new DateTimeImmutable((string)$row['forecast_at'], $timezone);
    } catch (Throwable) {
        continue;
    }
    if ($forecastTime < $windowStart || $forecastTime > $windowEnd) {
        continue;
    }
    $row['_local_time'] = $forecastTime->setTimezone($timezone)->format('H:i');
    $forecasts[] = $row;
}


/*
 * Historical ECMWF IFS HRES single-run backtest.
 * Runs are fetched only when an administrator explicitly requests them,
 * keeping ordinary page loads read-only and avoiding unnecessary API calls.
 */
$ecmwfRequested = (string)($_GET['ecmwf'] ?? '') === '1';
$ecmwfRuns = [];
$ecmwfErrors = [];
if ($ecmwfRequested) {
    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
    $runDate = $dateObject ?: new DateTimeImmutable('2026-12-05', $timezone);
    $runDefinitions = [
        $runDate->modify('-1 day')->format('Y-m-d') . 'T18:00' => 'Previous evening run',
        $runDate->format('Y-m-d') . 'T00:00' => 'Overnight run',
        $runDate->format('Y-m-d') . 'T06:00' => 'Morning run',
        $runDate->format('Y-m-d') . 'T12:00' => 'Midday run (later guidance)',
    ];

    foreach ($runDefinitions as $runTime => $runLabel) {
        $query = http_build_query([
            'latitude' => (float)$latitude,
            'longitude' => (float)$longitude,
            'hourly' => 'precipitation,rain,precipitation_probability',
            'models' => 'ecmwf_ifs',
            'run' => $runTime,
            'forecast_days' => 2,
            'timezone' => 'Africa/Johannesburg',
            'timeformat' => 'iso8601',
        ]);
        $url = 'https://single-runs-api.open-meteo.com/v1/forecast?' . $query;
        if (!function_exists('curl_init')) {
            $ecmwfErrors[$runTime] = 'PHP cURL is not enabled on this server.';
            continue;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_USERAGENT => 'GaugeIQ-RainfallVerification/1.0',
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (!is_string($body) || $body === '' || $httpCode < 200 || $httpCode >= 300) {
            $message = $curlError !== '' ? $curlError : 'Open-Meteo returned HTTP ' . $httpCode . '.';
            $ecmwfErrors[$runTime] = $message;
            continue;
        }
        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $ecmwfErrors[$runTime] = 'The archived model response was not valid JSON.';
            continue;
        }
        if (!is_array($payload) || !isset($payload['hourly']['time']) || !is_array($payload['hourly']['time'])) {
            $apiMessage = is_array($payload) ? (string)($payload['reason'] ?? $payload['error'] ?? '') : '';
            $ecmwfErrors[$runTime] = $apiMessage !== '' ? $apiMessage : 'No hourly forecast data was returned for this run.';
            continue;
        }

        $times = $payload['hourly']['time'];
        $precipitation = $payload['hourly']['precipitation'] ?? [];
        $rain = $payload['hourly']['rain'] ?? [];
        $probability = $payload['hourly']['precipitation_probability'] ?? [];
        $runUtc = new DateTimeImmutable($runTime . ':00', new DateTimeZone('UTC'));
        foreach ($times as $index => $validTime) {
            try {
                $valid = new DateTimeImmutable((string)$validTime, $timezone);
            } catch (Throwable) {
                continue;
            }
            if ($valid->format('Y-m-d') !== $date || $valid->format('H:i') < '12:00' || $valid->format('H:i') > '18:00') {
                continue;
            }
            $ecmwfRuns[] = [
                'run_time' => $runTime,
                'run_label' => $runLabel,
                'valid_time' => $valid->format('Y-m-d H:i'),
                'lead_hours' => round(($valid->getTimestamp() - $runUtc->getTimestamp()) / 3600, 1),
                'precipitation_mm' => $precipitation[$index] ?? null,
                'rain_mm' => $rain[$index] ?? null,
                'probability' => $probability[$index] ?? null,
            ];
        }
    }
}

$confirmationKey = 'rain_confirmation';
$confirmationStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
$confirmationStmt->execute([$confirmationKey]);
$confirmationRaw = $confirmationStmt->fetchColumn();
$rainConfirmation = is_string($confirmationRaw) && $confirmationRaw !== ''
    ? json_decode($confirmationRaw, true)
    : null;
if (!is_array($rainConfirmation)) $rainConfirmation = null;

$frameRows = [];
try {
    $frameStmt = $pdo->query('SELECT frame_type, frame_time, model_run_time, refreshed_at FROM gaugeiq_weather_map_frames ORDER BY frame_time ASC');
    $frameRows = $frameStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable) {
    $frameRows = [];
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#07131d">
<link rel="stylesheet" href="css/app.css?v=20261101-admin-action-buttons-v2">
<link rel="stylesheet" href="css/admin-console.css?v=20261205-eumetsat-service-theme">
<title>Rainfall Verification · GaugeIQ</title>
<style>
.rain-check-wrap{max-width:1100px;margin:0 auto;padding:24px 18px 56px}
.rain-check-intro{color:var(--admin-muted,#9aa9b7);line-height:1.55}
.rain-check-toolbar{display:flex;gap:12px;align-items:end;flex-wrap:wrap;margin:20px 0}
.rain-check-toolbar label{display:grid;gap:7px;color:var(--admin-muted,#9aa9b7);font-size:.82rem}
.rain-check-toolbar input{min-height:42px;padding:8px 12px;border:1px solid rgba(148,163,184,.28);border-radius:10px;background:#0b1b29;color:#fff}
.rain-check-table-wrap{overflow-x:auto}
.rain-check-table{width:100%;border-collapse:collapse;min-width:620px}
.rain-check-table th,.rain-check-table td{padding:11px 12px;text-align:left;border-bottom:1px solid rgba(148,163,184,.15);font-size:.88rem;white-space:nowrap}
.rain-check-table th{color:#9fb0bf;font-weight:600}
.rain-check-table td{color:#edf4f8}
.rain-check-empty{padding:18px;color:#a8b6c2}
.rain-check-note{padding:14px 16px;border:1px solid rgba(148,163,184,.2);border-radius:12px;background:rgba(11,27,41,.65);color:#b8c7d2;line-height:1.5}
.rain-check-stat{font-size:1.65rem;font-weight:700;color:#f4f8fb}
.rain-check-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:18px 0}
.rain-check-stat-card{padding:16px;border:1px solid rgba(148,163,184,.18);border-radius:12px;background:rgba(11,27,41,.6)}
.rain-check-stat-card small{display:block;color:#9fb0bf;margin-bottom:7px}
.rain-check-button{min-height:42px;padding:9px 16px;border:0;border-radius:10px;background:#d9e8f2;color:#10202c;font-weight:700}
</style>
</head>
<body class="gaugeiq-admin-page">
<main class="shell admin-shell admin-console rain-check-wrap">
<header class="admin-console-header">
    <a class="admin-brand" href="./admin.php" aria-label="GaugeIQ administration"><img src="branding/icon-192.png" alt="GaugeIQ" width="64" height="64"></a>
    <div class="admin-console-heading">
        <p class="admin-kicker">DATA INVESTIGATION</p>
        <h1>Rainfall verification</h1>
        <p class="admin-user">Signed in as <?= h(AdminAuth::username()) ?></p>
    </div>
    <nav class="admin-console-nav" aria-label="Page navigation">
        <a class="admin-console-link" href="admin.php">Administration</a>
        <a class="admin-console-link" href="./">Dashboard</a>
    </nav>
</header>

<p class="rain-check-intro">A read-only view of GaugeIQ's stored rainfall observations and saved hourly rainfall forecasts. Select the day you want to investigate, then share a screenshot of the tables.</p>

<form class="rain-check-toolbar" method="get">
    <label for="rainCheckDate">Investigation date
        <input id="rainCheckDate" type="date" name="date" value="<?= h($date) ?>">
    </label>
    <button class="rain-check-button" type="submit">Load records</button>
</form>

<section class="admin-panel">
    <div class="admin-panel-heading">
        <div><p class="admin-kicker">LOCATION 1 · <?= h($timezone->getName()) ?></p><h2><?= h($locationName) ?></h2><p class="admin-muted"><?= h($latitude) ?>, <?= h($longitude) ?></p></div>
    </div>
    <div class="rain-check-grid">
        <div class="rain-check-stat-card"><small>Stored observation records</small><div class="rain-check-stat"><?= count($readings) ?></div></div>
        <div class="rain-check-stat-card"><small>Saved forecast records</small><div class="rain-check-stat"><?= count($forecasts) ?></div></div>
        <div class="rain-check-stat-card"><small>Comparison window</small><div class="rain-check-stat">12:00–18:00</div></div>
    </div>
    <div class="rain-check-note">
        <strong>H60B reference:</strong> the downloaded sample was <strong>5 December 2026, 12:45 UTC (14:45 East London time)</strong>. Its decoded value at the GaugeIQ test coordinate was <strong>0.0 mm/h</strong>, with a pixel quality index of <strong>31%</strong>. This is a satellite estimate, not a rain-gauge measurement.
    </div>
</section>

<section class="admin-panel">
    <div class="admin-panel-heading"><div><p class="admin-kicker">RECORDED WEATHER HISTORY</p><h2>Rainfall observations</h2><p class="admin-muted">Values are stored in mm for the provider observation interval. Source is shown exactly as recorded.</p></div></div>
    <div class="rain-check-table-wrap">
    <?php if ($readings === []): ?>
        <p class="rain-check-empty">No stored rainfall observations were found in this window for Location 1.</p>
    <?php else: ?>
        <table class="rain-check-table"><thead><tr><th>Local time</th><th>Rainfall (mm)</th><th>Source</th><th>Recorded in DB</th><th>Temperature</th><th>Humidity</th></tr></thead><tbody>
        <?php foreach ($readings as $row): ?>
        <tr><td><?= h((string)$row['_local_time']) ?></td><td><?= $row['rainfall_mm'] === null ? '—' : h(number_format((float)$row['rainfall_mm'], 2)) ?></td><td><?= h((string)($row['source'] ?? 'Unspecified')) ?></td><td><?= h((string)$row['created_at']) ?></td><td><?= $row['temperature_c'] === null ? '—' : h(number_format((float)$row['temperature_c'], 1) . ' °C') ?></td><td><?= $row['humidity_percent'] === null ? '—' : h(number_format((float)$row['humidity_percent'], 0) . '%') ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    <?php endif; ?>
    </div>
</section>

<section class="admin-panel">
    <div class="admin-panel-heading"><div><p class="admin-kicker">SAVED FORECAST HISTORY</p><h2>Hourly rainfall forecasts</h2><p class="admin-muted">Forecast values and provider names are shown as stored; they are not observations.</p></div></div>
    <div class="rain-check-table-wrap">
    <?php if ($forecasts === []): ?>
        <p class="rain-check-empty">No saved forecast rows were found in this window. This table may contain Open-Meteo forecast records; it does not guarantee that historical ECMWF model runs were archived.</p>
    <?php else: ?>
        <table class="rain-check-table"><thead><tr><th>Forecast time</th><th>Precipitation (mm)</th><th>Rain (mm)</th><th>Probability</th><th>Source</th><th>Saved at</th></tr></thead><tbody>
        <?php foreach ($forecasts as $row): ?>
        <tr><td><?= h((string)$row['_local_time']) ?></td><td><?= $row['precipitation_mm'] === null ? '—' : h(number_format((float)$row['precipitation_mm'], 2)) ?></td><td><?= $row['rain_mm'] === null ? '—' : h(number_format((float)$row['rain_mm'], 2)) ?></td><td><?= h(number_format((float)$row['precipitation_probability_percent'], 0)) ?>%</td><td><?= h((string)$row['source']) ?></td><td><?= h((string)$row['created_at']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    <?php endif; ?>
    </div>
</section>


<section class="admin-panel">
    <div class="admin-panel-heading"><div><p class="admin-kicker">ARCHIVED ECMWF FORECASTS</p><h2>Historical IFS HRES single runs</h2><p class="admin-muted">Fetch the original archived ECMWF 9 km model runs for the selected date. These are forecasts from individual run initialisation times, not reanalysis.</p></div></div>
    <form class="rain-check-toolbar" method="get">
        <input type="hidden" name="date" value="<?= h($date) ?>">
        <input type="hidden" name="ecmwf" value="1">
        <button class="rain-check-button" type="submit">Fetch archived ECMWF runs</button>
    </form>
    <div class="rain-check-note">Four runs are requested: 18:00 UTC on the previous day, then 00:00, 06:00 and 12:00 UTC on the selected day. The 12:00 run is later guidance and was not available at the start of the 12:00–18:00 East London comparison window. Global model runs usually become available around 4–6 hours after initialisation, so the 06:00 run may also have been published after the window began.</div>
    <?php if (!$ecmwfRequested): ?>
        <p class="rain-check-empty">Press “Fetch archived ECMWF runs” to retrieve the historical model data from Open-Meteo.</p>
    <?php elseif ($ecmwfRuns === [] && $ecmwfErrors === []): ?>
        <p class="rain-check-empty">The API returned successfully, but no forecast timestamps matched this date and comparison window.</p>
    <?php else: ?>
        <?php if ($ecmwfErrors !== []): ?>
            <div class="rain-check-note"><strong>Some runs could not be retrieved:</strong><ul><?php foreach ($ecmwfErrors as $runTime => $error): ?><li><?= h($runTime) ?> — <?= h($error) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if ($ecmwfRuns !== []): ?>
            <div class="rain-check-table-wrap"><table class="rain-check-table"><thead><tr><th>Valid local time</th><th>Model run (UTC)</th><th>Run type</th><th>Lead time</th><th>Total precipitation (mm)</th><th>Rain (mm)</th><th>Probability</th></tr></thead><tbody>
            <?php foreach ($ecmwfRuns as $row): ?>
                <tr><td><?= h($row['valid_time']) ?></td><td><?= h($row['run_time']) ?></td><td><?= h($row['run_label']) ?></td><td><?= h(number_format((float)$row['lead_hours'], 1)) ?> h</td><td><?= $row['precipitation_mm'] === null ? '—' : h(number_format((float)$row['precipitation_mm'], 2)) ?></td><td><?= $row['rain_mm'] === null ? '—' : h(number_format((float)$row['rain_mm'], 2)) ?></td><td><?= $row['probability'] === null ? '—' : h(number_format((float)$row['probability'], 0)) . '%' ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="admin-panel">
    <div class="admin-panel-heading"><div><p class="admin-kicker">WEIGHTED RAIN EVIDENCE</p><h2>Rain confirmation assessment</h2><p class="admin-muted">Diagnostic output from the 40% ECMWF / 40% stored rainfall / 20% H60B evidence model. This does not yet replace the live Rain Radar.</p></div></div>
    <?php if ($rainConfirmation === null): ?>
        <p class="rain-check-empty">No weighted assessment has been stored yet. It will appear after the monitoring cron and EUMETSAT observation job have refreshed the evidence engine.</p>
    <?php else: ?>
        <div class="rain-check-grid">
            <div class="rain-check-stat-card"><small>Assessment</small><div class="rain-check-stat"><?= h((string)($rainConfirmation['status'] ?? 'unavailable')) ?></div></div>
            <div class="rain-check-stat-card"><small>Weighted score /100 · not probability</small><div class="rain-check-stat"><?= is_numeric($rainConfirmation['weighted_score'] ?? null) ? h(number_format((float)$rainConfirmation['weighted_score'], 1) . '%') : '—' ?></div></div>
            <div class="rain-check-stat-card"><small>Intensity</small><div class="rain-check-stat"><?= h((string)($rainConfirmation['intensity'] ?? 'unconfirmed')) ?></div></div>
            <div class="rain-check-stat-card"><small>Source weight available</small><div class="rain-check-stat"><?= h((string)($rainConfirmation['available_weight_percent'] ?? 0)) ?>%</div></div>
            <div class="rain-check-stat-card"><small>Updated</small><div class="rain-check-stat"><?= h((string)($rainConfirmation['updated_at'] ?? '—')) ?></div></div>
        </div>
        <div class="rain-check-table-wrap"><table class="rain-check-table"><thead><tr><th>Evidence source</th><th>Weight</th><th>Evidence score</th><th>Weighted points</th><th>Rate / detail</th><th>Valid time</th></tr></thead><tbody>
        <?php foreach (['ecmwf' => 'ECMWF guidance', 'recorded' => 'Recorded rainfall', 'h60b' => 'H60B satellite'] as $sourceKey => $sourceLabel): ?>
            <?php $sourceData = is_array($rainConfirmation['sources'][$sourceKey] ?? null) ? $rainConfirmation['sources'][$sourceKey] : []; ?>
            <tr>
                <td><?= h($sourceLabel) ?><?= !empty($sourceData['available']) ? '' : ' · unavailable' ?></td>
                <td><?= h((string)($sourceData['weight_percent'] ?? '—')) ?>%</td>
                <td><?= is_numeric($sourceData['score'] ?? null) ? h(number_format((float)$sourceData['score'], 1)) : '—' ?></td>
                <td><?= is_numeric($sourceData['weighted_points'] ?? null) ? h(number_format((float)$sourceData['weighted_points'], 1)) : '—' ?></td>
                <td>
                    <?php if (is_numeric($sourceData['rate_mm_per_hour'] ?? null)): ?>
                        <?= h(number_format((float)$sourceData['rate_mm_per_hour'], 2)) ?> mm/h
                    <?php elseif (is_numeric($sourceData['nearest_distance_km'] ?? null)): ?>
                        <?= h((string)($sourceData['intensity'] ?? 'rain')) ?> · <?= h(number_format((float)$sourceData['nearest_distance_km'], 1)) ?> km
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td><?= h((string)($sourceData['valid_at'] ?? $sourceData['latest_observation_at'] ?? '—')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <div class="rain-check-note"><?= h((string)($rainConfirmation['interpretation'] ?? 'Weighted evidence is not a probability of rain.')) ?></div>
    <?php endif; ?>
</section>

<section class="admin-panel">
    <div class="admin-panel-heading"><div><p class="admin-kicker">ECMWF MODEL FRAMES</p><h2>Currently retained model frames</h2><p class="admin-muted">This is the current frame cache, not a historical forecast archive.</p></div></div>
    <?php if ($frameRows === []): ?><p class="rain-check-empty">No ECMWF frame metadata is currently available.</p><?php else: ?>
    <div class="rain-check-table-wrap"><table class="rain-check-table"><thead><tr><th>Frame type</th><th>Valid time</th><th>Model run</th><th>Refreshed</th></tr></thead><tbody>
    <?php foreach ($frameRows as $frame): ?><tr><td><?= h((string)$frame['frame_type']) ?></td><td><?= h((string)$frame['frame_time']) ?></td><td><?= h((string)$frame['model_run_time']) ?></td><td><?= h((string)$frame['refreshed_at']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>

<p class="rain-check-intro">Historical ECMWF runs are fetched on demand from Open-Meteo's Single Runs API. This page does not alter stored readings or classify rain as confirmed.</p>
</main>
</body>
</html>
