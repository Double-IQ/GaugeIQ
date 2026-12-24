<?php
declare(strict_types=1);

require __DIR__ . '/../app/AdminAuth.php';
require __DIR__ . '/../app/Database.php';
require __DIR__ . '/../app/Version.php';
require __DIR__ . '/../app/GaugeIQReleaseUpdater.php';

AdminAuth::requireLogin();
$csrf = AdminAuth::csrfToken();
$config = require __DIR__ . '/../config/local.php';
$database = new Database($config);
$pdo = $database->pdo();
$updater = new GaugeIQReleaseUpdater(dirname(__DIR__));
$currentVersion = GaugeIQVersion::VERSION;
$settingQuery = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
$settingQuery->execute(['automatic_release_updates']);
$automaticUpdatesEnabled = $settingQuery->fetchColumn() !== '0';
$release = null;
$error = '';
$success = '';

function updatePageEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function gaugeIqUpdaterLog(string $message): void
{
    $directory = dirname(__DIR__) . '/storage/logs';
    if (!is_dir($directory)) {
        @mkdir($directory, 0750, true);
    }
    if (is_dir($directory) && is_writable($directory)) {
        @file_put_contents(
            $directory . '/gaugeiq-updater.log',
            '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . str_replace(["\\r", "\\n"], ' ', $message) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AdminAuth::verifyCsrf((string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        $error = 'Your security token expired. Reload this page and try again.';
    } else {
        try {
            if ((string)($_POST['action'] ?? '') === 'save_setting') {
                $automaticUpdatesEnabled = (string)($_POST['enabled'] ?? '0') === '1';
                if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    $save = $pdo->prepare('INSERT INTO gaugeiq_settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
                } else {
                    $save = $pdo->prepare('INSERT INTO gaugeiq_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
                }
                $save->execute(['automatic_release_updates', $automaticUpdatesEnabled ? '1' : '0']);
                $release = $updater->latestRelease();
                $success = $automaticUpdatesEnabled ? 'Automatic release installation is enabled.' : 'Automatic release installation is paused.';
                gaugeIqUpdaterLog($success);
            } else {
                @set_time_limit(0);
                $release = $updater->latestRelease();
                if (version_compare($release['version'], $currentVersion, '<=')) {
                    throw new RuntimeException('GaugeIQ is already on the latest published version.');
                }
                $installed = $updater->install($release);
                $success = 'GaugeIQ ' . $installed . ' was installed and verified successfully.';
                gaugeIqUpdaterLog('Installed GaugeIQ ' . $installed . ' successfully.');
                $currentVersion = $installed;
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            gaugeIqUpdaterLog('Update failed: ' . $error);
        }
    }
} else {
    try {
        $release = $updater->latestRelease();
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
        gaugeIqUpdaterLog('Update check failed: ' . $error);
    }
}

$updateAvailable = $release !== null && version_compare($release['version'], $currentVersion, '>');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#07131d">
<link rel="stylesheet" href="css/app.css?v=20261224-safe-updater">
<link rel="stylesheet" href="css/admin-console.css?v=20261224-safe-updater">
<title>Software updates · GaugeIQ</title>
<style>
.updater-panel{max-width:760px;margin:24px auto;padding:22px;border:1px solid var(--border);border-radius:18px;background:var(--card)}
.updater-version-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:20px 0}
.updater-version{padding:16px;border:1px solid var(--border);border-radius:12px;background:var(--surface)}
.updater-version span{display:block;color:var(--muted);font-size:12px;font-weight:750;letter-spacing:.08em;text-transform:uppercase}
.updater-version strong{display:block;margin-top:7px;font-size:21px}
.updater-message{padding:13px 15px;margin:16px 0;border:1px solid var(--border);border-radius:12px;overflow-wrap:anywhere}
.updater-error{border-color:#d97706}.updater-success{border-color:#16a34a}
.updater-actions{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-top:20px}
.updater-install{padding:12px 18px;border:0;border-radius:10px;background:var(--accent);color:#fff;font-weight:800;cursor:pointer}
.updater-install:disabled{opacity:.55;cursor:not-allowed}
.updater-note{color:var(--muted);font-size:13px;line-height:1.6}
@media(max-width:520px){.updater-version-grid{grid-template-columns:1fr}.updater-panel{padding:16px}}
</style>
</head>
<body class="gaugeiq-admin-page">
<main class="shell admin-shell admin-console">
<header class="admin-console-header">
    <a class="admin-brand" href="admin.php" aria-label="Back to GaugeIQ administration"><img src="branding/icon-192.png" alt="GaugeIQ" width="64" height="64"></a>
    <div class="admin-console-heading"><p class="admin-kicker">SYSTEM CONTROL CENTRE</p><h1>Software updates</h1></div>
    <div class="admin-header-account"><span class="admin-header-version">GAUGEIQ · VERSION <?= updatePageEscape($currentVersion) ?></span><p class="admin-user">Signed in as <strong><?= updatePageEscape(AdminAuth::username()) ?></strong></p></div>
    <nav class="admin-console-nav" aria-label="Admin navigation"><a class="admin-console-link" href="admin.php">Administration</a><a class="admin-console-link admin-signout" href="logout.php">Sign out</a></nav>
</header>
<section class="updater-panel">
    <p class="admin-kicker">VERIFIED RELEASE INSTALLER</p>
    <h2>GaugeIQ software</h2>
    <p class="updater-note">Checks the official GaugeIQ GitHub release, verifies its SHA-256 checksum, validates the package, and installs it with automatic rollback if a file operation fails.</p>
    <div class="updater-version-grid">
        <div class="updater-version"><span>Installed version</span><strong><?= updatePageEscape($currentVersion) ?></strong></div>
        <div class="updater-version"><span>Latest published release</span><strong><?= $release ? updatePageEscape($release['version']) : 'Unavailable' ?></strong></div>
    </div>
    <?php if ($error !== ''): ?><div class="updater-message updater-error" role="alert"><?= updatePageEscape($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="updater-message updater-success" role="status"><?= updatePageEscape($success) ?></div><?php endif; ?>
    <?php if ($release && $release['url'] !== ''): ?><p><a href="<?= updatePageEscape($release['url']) ?>" target="_blank" rel="noopener noreferrer">View release notes</a></p><?php endif; ?>
    <form method="post" class="updater-actions">
        <input type="hidden" name="csrf" value="<?= updatePageEscape($csrf) ?>">
        <input type="hidden" name="action" value="save_setting">
        <input type="hidden" name="enabled" value="0">
        <label><input type="checkbox" name="enabled" value="1" <?= $automaticUpdatesEnabled ? 'checked' : '' ?>> Allow automatic installation of stable releases</label>
        <button class="admin-console-button" type="submit">Save automatic update setting</button>
    </form>
    <p class="updater-note">The scheduled updater runs through <code>cron/update-release.php</code> on the 15-minute cPanel schedule. You can pause automatic installation here; manual installation remains available.</p>
    <?php if ($updateAvailable): ?>
    <form method="post" class="updater-actions">
        <input type="hidden" name="csrf" value="<?= updatePageEscape($csrf) ?>">
        <input type="hidden" name="action" value="install">
        <button class="updater-install" type="submit">Install GaugeIQ <?= updatePageEscape($release['version']) ?></button>
    </form>
    <?php elseif ($release && !$error && $success === ''): ?>
    <p class="updater-message" role="status">GaugeIQ is up to date.</p>
    <?php endif; ?>
    <p class="updater-note">Your config/local.php, config/observed-feeds.env, database, user data, and storage files are excluded from installation. Temporary recovery files are removed after a successful update.</p>
</section>
<footer class="admin-console-footer"><span>GAUGЕIQ · SOFTWARE UPDATES</span><a href="admin.php">Return to administration</a></footer>
</main>
</body>
</html>
