<?php
declare(strict_types=1);

require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/Schema.php';
require __DIR__ . '/../app/AdminAuth.php';
require __DIR__ . '/../app/Version.php';
require_once __DIR__ . '/../app/H60BRainIntelligence.php';

$config = require __DIR__ . '/../config/local.php';
date_default_timezone_set('Africa/Johannesburg');
$db = new Database($config);
$pdo = $db->pdo();
migrateDatabase($pdo);
AdminAuth::requireLogin();
$csrf = AdminAuth::csrfToken();
$updated = trim((string)($_GET['updated'] ?? ''));
$updateError = isset($_GET['update_error']);
$notice = '';
$errors = [];

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function notificationDeviceLabel(?string $userAgent): string {
    $ua = (string)$userAgent;
    $platform = 'Unknown device';
    if (stripos($ua, 'iPhone') !== false) $platform = 'iPhone';
    elseif (stripos($ua, 'iPad') !== false) $platform = 'iPad';
    elseif (stripos($ua, 'Android') !== false) $platform = 'Android device';
    elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) $platform = 'Mac';
    elseif (stripos($ua, 'Windows') !== false) $platform = 'Windows PC';
    elseif (stripos($ua, 'Linux') !== false) $platform = 'Linux device';

    $browser = 'Browser';
    if (stripos($ua, 'Edg/') !== false) $browser = 'Microsoft Edge';
    elseif (stripos($ua, 'CriOS/') !== false || stripos($ua, 'Chrome/') !== false) $browser = 'Chrome';
    elseif (stripos($ua, 'FxiOS/') !== false || stripos($ua, 'Firefox/') !== false) $browser = 'Firefox';
    elseif (stripos($ua, 'Safari/') !== false) $browser = 'Safari';
    return $platform . ' · ' . $browser;
}

function gaugeSetting(PDO $pdo, string $key, ?string $fallback = null): ?string {
    $stmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $fallback : (string)$value;
}

function saveGaugeSetting(PDO $pdo, string $key, string $value): void {
    if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $stmt = $pdo->prepare("INSERT INTO gaugeiq_settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value");
    } else {
        $stmt = $pdo->prepare("INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    }
    $stmt->execute([$key, $value]);
}

$enabledRuleCount = (int)$pdo->query('SELECT COUNT(*) FROM gaugeiq_alert_rules WHERE location_id = 1 AND enabled = 1')->fetchColumn();
$automaticReleaseUpdatesEnabled = gaugeSetting($pdo, 'automatic_release_updates', '1') !== '0';
$updatesSaved = isset($_GET['updates_saved']);
$secondLocationEnabled = gaugeSetting($pdo, 'second_location_enabled', '0') === '1';
$secondLocationName = gaugeSetting($pdo, 'second_location_name', 'Location 2') ?? 'Location 2';
$secondTimezoneName = 'Africa/Johannesburg';
try { $secondTimezone = new DateTimeZone($secondTimezoneName); } catch (Throwable) { $secondTimezone = new DateTimeZone('UTC'); }
$secondMonitorSuccess = null;
$secondMonitorError = '';
$secondEnabledRuleCount = 0;
if ($secondLocationEnabled) {
    $secondMonitorStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $secondMonitorStmt->execute(['monitor_last_success_at_location_2']);
    $secondMonitorValue = $secondMonitorStmt->fetchColumn();
    $secondMonitorSuccess = is_string($secondMonitorValue) && $secondMonitorValue !== '' ? $secondMonitorValue : null;
    $secondErrorStmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $secondErrorStmt->execute(['monitor_last_error_location_2']);
    $secondErrorValue = $secondErrorStmt->fetchColumn();
    $secondMonitorError = $secondErrorValue === false ? '' : (string)$secondErrorValue;
    $secondRulesStmt = $pdo->prepare('SELECT COUNT(*) FROM gaugeiq_alert_rules WHERE location_id = 2 AND enabled = 1');
    $secondRulesStmt->execute();
    $secondEnabledRuleCount = (int)$secondRulesStmt->fetchColumn();
}

$checkMinutes = max(1, (int)$config['pressure']['check_interval_minutes']);
$monitorCronMinutes = 15;
$monitorSettings = [];
foreach ($pdo->query("SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN ('monitor_last_success_at', 'monitor_last_error')") as $setting) {
    $monitorSettings[(string)$setting['key']] = (string)$setting['value'];
}
$lastMonitorAt = $monitorSettings['monitor_last_success_at'] ?? null;
$monitorError = $monitorSettings['monitor_last_error'] ?? '';
$nextMonitorAt = $lastMonitorAt ? strtotime($lastMonitorAt) + ($monitorCronMinutes * 60) : null;
$monitorAge = $lastMonitorAt ? time() - (int)strtotime($lastMonitorAt) : null;
$monitorHealthy = $monitorAge !== null && $monitorAge <= ($monitorCronMinutes * 60 * 1.5);
$cronScript = realpath(__DIR__ . '/../cron/check-pressure.php') ?: (__DIR__ . '/../cron/check-pressure.php');
$cronCommand = '/usr/local/bin/php -q ' . escapeshellarg($cronScript);

// Show the actual native H60B observation and expose its independent refresh job.
// The dashboard itself remains read-only; this job owns the database snapshot.
$h60bSnapshotRaw = gaugeSetting($pdo, 'h60b_rain_intelligence');
$h60bSnapshot = is_string($h60bSnapshotRaw) && $h60bSnapshotRaw !== ''
    ? json_decode($h60bSnapshotRaw, true)
    : null;
$h60bObservedAt = is_array($h60bSnapshot)
    ? (string)($h60bSnapshot['native_observation']['valid_at'] ?? '')
    : '';
$h60bUpdatedAt = is_array($h60bSnapshot) ? (string)($h60bSnapshot['updated_at'] ?? '') : '';
$h60bHealth = H60BRainIntelligence::observationHealth($h60bObservedAt);
$h60bPublisherFallbackConfigured = trim((string)($config['github_actions']['token'] ?? '')) !== '';
$h60bRefreshScript = realpath(__DIR__ . '/../cron/check-h60b.php') ?: (__DIR__ . '/../cron/check-h60b.php');
$h60bPhpBinary = is_file('/opt/cpanel/ea-php84/root/usr/bin/php')
    ? '/opt/cpanel/ea-php84/root/usr/bin/php'
    : '/usr/local/bin/php';
$h60bCronCommand = $h60bPhpBinary . ' -q ' . escapeshellarg($h60bRefreshScript) .
    ' >> ' . escapeshellarg(dirname(__DIR__) . '/h60b-cron.log') . ' 2>&1';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#07131d">
<link rel="stylesheet" href="css/app.css?v=20261101-admin-action-buttons-v2">
<link rel="stylesheet" href="css/alerts.css?v=20261029-notification-devices">
<link rel="stylesheet" href="css/admin-console.css?v=20261205-eumetsat-service-theme">
<link rel="stylesheet" href="css/admin-interactions.css?v=20261116-hud-feedback">
<title>GaugeIQ Administration</title>
</head>
<body class="gaugeiq-admin-page" data-gaugeiq-version="<?= h(GaugeIQVersion::VERSION) ?>">
<div id="gaugeiqUpdateLoadingScreen" class="gaugeiq-update-loading-screen" role="status" aria-live="polite" aria-label="Updating GaugeIQ" hidden>
    <img src="/branding/gaugeiq-logo-dark-background-original.png" alt="GaugeIQ" width="300" height="120" fetchpriority="high">
    <p>Updating GaugeIQ…</p>
    <div class="gaugeiq-update-progress" role="progressbar" aria-label="Update in progress" aria-valuetext="Update running">
        <span></span>
    </div>
    <small>Please keep this page open while the update is installed.</small>
</div>
<main class="shell admin-shell admin-console">
<header class="admin-console-header">
    <a class="admin-brand" href="./" aria-label="GaugeIQ dashboard">
        <img src="branding/icon-192.png" alt="GaugeIQ app icon" width="64" height="64">
    </a>
    <div class="admin-console-heading">
        <p class="admin-kicker">SYSTEM CONTROL CENTRE</p>
        <h1>Administration</h1>
        <p class="admin-user">Signed in as <?= h(AdminAuth::username()) ?></p>
    </div>
    <nav class="admin-console-nav" aria-label="Admin navigation">
        <a class="admin-console-link" href="./">Back to GaugeIQ</a>
        <a class="admin-console-link" href="rainfall-verification.php">Rainfall verification</a>
        <a class="admin-console-link admin-signout" href="logout.php">Sign out</a>
    </nav>
</header>

<?php if ($updated !== ''): ?>
<section class="admin-notice admin-notice-success" role="status"><strong>GaugeIQ was updated to <?= h($updated) ?>.</strong><p>Return to the dashboard to verify the new release.</p></section>
<?php endif; ?>
<?php if ($updateError): ?>
<section class="admin-notice admin-notice-error" role="alert"><strong>GaugeIQ could not complete the update.</strong><p>For details, open <code>storage/update/manual-update.log</code> in cPanel File Manager inside the GaugeIQ project folder.</p></section>
<?php endif; ?>
<?php if ($updatesSaved): ?><div class="admin-notice admin-notice-success" role="status">Automatic release update setting saved.</div><?php endif; ?>
<?php if ($notice): ?><div class="admin-notice"><?= h($notice) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="admin-notice admin-notice-error"><?php foreach ($errors as $error): ?><div><?= h($error) ?></div><?php endforeach; ?></div><?php endif; ?>

<section class="admin-panel admin-updates-panel" aria-labelledby="updatesTitle" hidden>
    <div class="admin-updates-icon" aria-hidden="true">↻</div>
    <div class="admin-updates-copy"><p class="admin-kicker">MAINTENANCE</p><h2 id="updatesTitle">Software updates</h2><p id="adminUpdateStatus" class="admin-muted">Checking for the latest release…</p></div>
    <div id="adminUpdateDetails" class="admin-update-details" hidden>
        <p><strong id="adminLatestVersion"></strong></p>
        <form method="post" action="admin-update.php">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="version" id="adminUpdateVersion">
            <button class="admin-console-button button-link" type="submit">Install update <span aria-hidden="true">→</span></button>
        </form>
    </div>
</section>

<section class="admin-panel admin-auto-update-panel" aria-labelledby="automaticUpdatesTitle">
    <div class="admin-panel-heading">
        <div><p class="admin-kicker">RELEASE MANAGEMENT</p><h2 id="automaticUpdatesTitle">Automatic release updates</h2>
        <p class="admin-muted">The existing check-pressure.php cPanel cron installs published stable releases after a successful monitoring cycle. When this setting is off, GaugeIQ skips release checks and installation. Manual updates remain available.</p></div>
        <span class="admin-status-pill <?= $automaticReleaseUpdatesEnabled ? 'is-good' : 'is-warn' ?>"><span aria-hidden="true"></span><?= $automaticReleaseUpdatesEnabled ? 'Automatic updates enabled' : 'Automatic updates paused' ?></span>
    </div>
    <form method="post" action="admin-auto-updates.php" class="admin-auto-update-form">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="enabled" value="0">
        <label class="admin-auto-update-control">
            <input type="checkbox" name="enabled" value="1" <?= $automaticReleaseUpdatesEnabled ? 'checked' : '' ?>>
            <span><strong>Allow automatic installation of stable releases</strong><small>Turn off to keep the scheduled cron active but skip all automatic update checks.</small></span>
        </label>
        <button class="admin-console-button" type="submit">Save update setting</button>
    </form>
</section>


<section class="admin-panel admin-monitor-panel" aria-labelledby="monitoringTitle">
    <div class="admin-panel-heading">
        <div><p class="admin-kicker">LIVE SYSTEM OVERVIEW</p><h2 id="monitoringTitle">System monitor</h2><p class="admin-muted">GaugeIQ's scheduled 15-minute background monitor.</p>
        <p class="admin-muted">Set the existing check-pressure.php cron to minutes 12,27,42,57 each hour. It also installs available stable releases when automatic updates are enabled. For observed-feed publisher fallback, add a fine-grained token with Contents read and Actions read/write permissions as github_actions.token in config/local.php. The H60B workflow starts the lightning publisher after it completes.</p></div>
        <span class="admin-status-pill <?= $monitorHealthy ? 'is-good' : 'is-warn' ?>"><span aria-hidden="true"></span><?= $monitorHealthy ? 'Monitoring active' : 'Check required' ?></span>
    </div>
    <div class="admin-metrics-grid">
        <div class="admin-metric"><span>Last successful check</span><strong><?= $lastMonitorAt ? htmlspecialchars(date('H:i', (int)strtotime($lastMonitorAt)), ENT_QUOTES) : 'Not yet' ?></strong><small><?= $lastMonitorAt ? htmlspecialchars(date('d M Y', (int)strtotime($lastMonitorAt)), ENT_QUOTES) : 'No successful check recorded' ?></small></div>
        <div class="admin-metric"><span>Next expected check</span><strong><?= $nextMonitorAt ? htmlspecialchars(date('H:i', $nextMonitorAt), ENT_QUOTES) : 'Waiting' ?></strong><small><?= $nextMonitorAt ? htmlspecialchars(date('d M Y', $nextMonitorAt), ENT_QUOTES) : 'Awaiting scheduled monitor' ?></small></div>
        <div class="admin-metric"><span>Active alert rules</span><strong><?= $enabledRuleCount ?></strong><small>Location 1</small></div>
    </div>
    <?php if ($monitorError): ?><p class="admin-monitor-warning">Location 1 · <?= htmlspecialchars($monitorError, ENT_QUOTES) ?></p><?php endif; ?>
    <?php if ($secondLocationEnabled):
        $secondMonitorAge = $secondMonitorSuccess ? time() - (int)strtotime($secondMonitorSuccess) : null;
        $secondMonitorHealthy = $secondMonitorAge !== null && $secondMonitorAge <= ($monitorCronMinutes * 60 * 1.5);
        $secondNextMonitorAt = $secondMonitorSuccess ? strtotime($secondMonitorSuccess) + ($monitorCronMinutes * 60) : null;
    ?>
    <div class="admin-location-monitor">
        <div class="admin-location-monitor-heading"><div><h3><?= h($secondLocationName) ?></h3><p class="admin-muted">Independent scheduled monitoring</p></div><span class="admin-status-pill <?= $secondMonitorHealthy ? 'is-good' : 'is-warn' ?>"><span aria-hidden="true"></span><?= $secondMonitorHealthy ? 'Monitoring active' : 'Check required' ?></span></div>
        <div class="admin-metrics-grid">
            <div class="admin-metric"><span>Last successful check</span><strong><?= $secondMonitorSuccess ? (new DateTimeImmutable('@' . (int)strtotime($secondMonitorSuccess)))->setTimezone($secondTimezone)->format('H:i') : 'Not yet' ?></strong><small><?= $secondMonitorSuccess ? (new DateTimeImmutable('@' . (int)strtotime($secondMonitorSuccess)))->setTimezone($secondTimezone)->format('d M Y') : 'No successful check recorded' ?></small></div>
            <div class="admin-metric"><span>Next expected check</span><strong><?= $secondNextMonitorAt ? (new DateTimeImmutable('@' . $secondNextMonitorAt))->setTimezone($secondTimezone)->format('H:i') : 'Waiting' ?></strong><small><?= $secondNextMonitorAt ? (new DateTimeImmutable('@' . $secondNextMonitorAt))->setTimezone($secondTimezone)->format('d M Y') : 'Awaiting scheduled monitor' ?></small></div>
            <div class="admin-metric"><span>Active alert rules</span><strong><?= $secondEnabledRuleCount ?></strong><small><?= h($secondLocationName) ?></small></div>
        </div>
        <?php if ($secondMonitorError): ?><p class="admin-monitor-warning"><?= htmlspecialchars($secondMonitorError, ENT_QUOTES) ?></p><?php endif; ?>
    </div>
    <?php endif; ?>
</section>

<section class="admin-panel admin-monitor-panel" aria-labelledby="h60bRefreshTitle">
    <div class="admin-panel-heading">
        <div>
            <p class="admin-kicker">NATIVE PRECIPITATION DATA</p>
            <h2 id="h60bRefreshTitle">H60B Satellite Precipitation refresh</h2>
            <p class="admin-muted">This dedicated job runs every 15 minutes, checks that the H60B publisher is running, and refreshes the native NetCDF satellite precipitation snapshot. If GitHub's scheduled events are delayed, it uses the configured github_actions.token fallback.</p>
        </div>
        <span class="admin-status-pill <?= $h60bHealth['status'] === 'online' ? 'is-good' : 'is-warn' ?>"><span aria-hidden="true"></span><?= h(strtoupper($h60bHealth['status'])) ?></span>
    </div>
    <div class="admin-metrics-grid">
        <div class="admin-metric"><span>Latest native observation</span><strong><?= $h60bObservedAt !== '' && strtotime($h60bObservedAt) !== false ? h(gmdate('H:i', (int)strtotime($h60bObservedAt)) . ' UTC') : 'Not recorded' ?></strong><small><?= $h60bObservedAt !== '' && strtotime($h60bObservedAt) !== false ? h(gmdate('d M Y', (int)strtotime($h60bObservedAt))) : 'Waiting for a native H60B observation' ?></small></div>
        <div class="admin-metric"><span>Snapshot last refreshed</span><strong><?= $h60bUpdatedAt !== '' && strtotime($h60bUpdatedAt) !== false ? h(gmdate('H:i', (int)strtotime($h60bUpdatedAt)) . ' UTC') : 'Not recorded' ?></strong><small><?= $h60bUpdatedAt !== '' && strtotime($h60bUpdatedAt) !== false ? h(gmdate('d M Y', (int)strtotime($h60bUpdatedAt))) : 'Dedicated refresh has not completed' ?></small></div>
        <div class="admin-metric"><span>Observation age</span><strong><?= is_int($h60bHealth['age_seconds']) ? h((string)floor($h60bHealth['age_seconds'] / 60) . ' min') : 'Unknown' ?></strong><small>Measured from the satellite observation, not download time</small></div>
        <div class="admin-metric"><span>Publisher fallback</span><strong><?= $h60bPublisherFallbackConfigured ? 'Configured' : 'Not configured' ?></strong><small><?= $h60bPublisherFallbackConfigured ? 'GitHub Actions can be dispatched by cron' : 'Set github_actions.token for missed scheduled runs' ?></small></div>
    </div>
    <p class="admin-muted">Add this command as a separate cPanel Cron Job with schedule <code>*/15 * * * *</code>:</p>
    <p class="admin-cron-command"><code><?= h($h60bCronCommand) ?></code></p>
    <p class="admin-muted">The job uses a shared lock with the main monitor, so the two refresh paths cannot write the H60B snapshot simultaneously. Log: <code>h60b-cron.log</code> in the GaugeIQ project folder.</p>
</section>

    <section class="eumetsat-health-card" id="eumetsatHealth" aria-labelledby="eumetsatHealthTitle" aria-live="polite">
        <details class="eumetsat-health-details">
            <summary class="eumetsat-health-heading">
                <span class="eumetsat-health-heading-copy">
                    <span class="eumetsat-health-kicker">SATELLITE DATA SERVICE</span>
                    <span class="eumetsat-health-title" id="eumetsatHealthTitle">EUMETSAT Service Health</span>
                </span>
                <span class="eumetsat-health-summary-side">
                    <span class="eumetsat-health-overall is-checking" id="eumetsatHealthOverall">Checking feeds…</span>
                    <span class="eumetsat-health-expand-label">View details</span>
                </span>
            </summary>
            <div class="eumetsat-health-content">
                <p class="eumetsat-health-summary" id="eumetsatHealthSummary">Checking the latest cloud and precipitation observations.</p>
                <div class="eumetsat-health-feeds">
                    <div class="eumetsat-health-feed">
                        <span class="eumetsat-health-feed-name">Cloud imagery</span>
                        <strong class="eumetsat-health-feed-state is-checking" id="eumetsatCloudState">Checking…</strong>
                        <small id="eumetsatCloudTime">Latest observation —</small>
                    </div>
                    <div class="eumetsat-health-feed">
                        <span class="eumetsat-health-feed-name">Precipitation (H60B)</span>
                        <strong class="eumetsat-health-feed-state is-checking" id="eumetsatRainState">Checking…</strong>
                        <small id="eumetsatRainTime">Latest observation —</small>
                    </div>
                    <div class="eumetsat-health-feed eumetsat-health-shared">
                        <span class="eumetsat-health-feed-name">Latest shared observation</span>
                        <strong id="eumetsatSharedAge">—</strong>
                        <small id="eumetsatHealthChecked">Last checked —</small>
                    </div>
                </div>
                <div class="eumetsat-health-links">
                    <span>Feed timing is measured from EUMETSAT’s live catalogue.</span>
                    <a href="https://vmasif.eumetsat.int/ossi/" target="_blank" rel="noopener noreferrer">Official service status</a>
                    <a href="https://masif.eumetsat.int/uns/" target="_blank" rel="noopener noreferrer">Service alerts</a>
                </div>
            </div>
        </details>
    </section>



<div class="admin-section-label"><span>CONTROL MODULES</span><i></i></div>
<div class="admin-module-grid">
    <a class="admin-module admin-module-alerts weather-alerts-link" href="alerts.php?location=1">
        <div class="admin-module-icon" aria-hidden="true">◉</div><p class="admin-kicker">WEATHER ALERTS</p><h2>Alerts</h2>
    </a>

    <a class="admin-module location-history-link-card" href="location-history.php">
        <div class="admin-module-icon" aria-hidden="true">⌖</div><p class="admin-kicker">CONFIGURATION</p><h2>Location &amp; history</h2>
    </a>

    <a class="admin-module formula-console-link-card" href="formula-console.php">
        <div class="admin-module-icon" aria-hidden="true">◈</div><p class="admin-kicker">FORECAST ENGINE</p><h2>Formula Console</h2>
    </a>

    <label class="admin-module appearance-card" for="themeSelect">
        <div class="admin-module-icon" aria-hidden="true">⚙</div><p class="admin-kicker">APPEARANCE</p><h2>Interface theme</h2>
        <select id="themeSelect" class="theme-select admin-theme-select" aria-label="Interface theme">
            <option value="system">Follow device</option><option value="light">Light</option><option value="dark">Dark</option>
        </select>
    </label>
</div>

<footer class="admin-console-footer"><span>GAUGЕIQ · ADMINISTRATION</span><a href="./">Return to dashboard</a></footer>

<script src="js/admin-interactions.js?v=20261120-admin-action-shine" defer></script>
<script src="js/admin.js?v=20261214-hide-updates-until-available" defer></script>

<script src="js/admin-eumetsat-health.js?v=20261204-live-health" defer></script>
<script src="js/alerts.js?v=20261016-wvi-alerts" defer></script>
</main>
</body>
</html>