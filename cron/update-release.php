<?php
declare(strict_types=1);

/**
 * Scheduled automatic release installer.
 * Configure the existing cPanel job to run this file every 15 minutes.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$configPath = $root . '/config/local.php';
if (!is_file($configPath)) {
    fwrite(STDERR, "GaugeIQ is not installed; automatic update skipped.\n");
    exit(2);
}

require_once $root . '/app/Database.php';
require_once $root . '/app/Version.php';
require_once $root . '/app/GaugeIQReleaseUpdater.php';

$logDirectory = $root . '/storage/logs';
if (!is_dir($logDirectory)) {
    @mkdir($logDirectory, 0750, true);
}
$log = static function (string $message) use ($logDirectory): void {
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL;
    if (is_dir($logDirectory) && is_writable($logDirectory)) {
        @file_put_contents($logDirectory . '/gaugeiq-updater.log', $line, FILE_APPEND | LOCK_EX);
    }
    echo $line;
};

$lockHandle = null;
try {
    if (!is_dir($root . '/storage/update-work') &&
        !mkdir($root . '/storage/update-work', 0700, true) &&
        !is_dir($root . '/storage/update-work')) {
        throw new RuntimeException('Could not create the updater lock directory.');
    }
    $lockHandle = fopen($root . '/storage/update-work/automatic-update.lock', 'c');
    if (!is_resource($lockHandle) || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        $log('Automatic update skipped: another updater process is active.');
        exit(0);
    }

    $config = require $configPath;
    $database = new Database($config);
    $setting = $database->pdo()->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $setting->execute(['automatic_release_updates']);
    $enabled = $setting->fetchColumn();
    if ($enabled !== false && (string)$enabled === '0') {
        $log('Automatic release updates are disabled in GaugeIQ settings.');
        exit(0);
    }

    $updater = new GaugeIQReleaseUpdater($root);
    $release = $updater->latestRelease();
    $currentVersion = GaugeIQVersion::VERSION;
    if (version_compare($release['version'], $currentVersion, '<=')) {
        $log('GaugeIQ is up to date at v' . $currentVersion . '.');
        exit(0);
    }

    $installed = $updater->install($release);
    $log('Automatic update completed: v' . $currentVersion . ' → v' . $installed . '.');
} catch (Throwable $error) {
    $log('Automatic update failed: ' . $error->getMessage());
    exit(1);
} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
