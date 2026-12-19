<?php
declare(strict_types=1);

/**
 * Refresh the native H-SAF H60B Rain Radar snapshot independently of the
 * general weather/pressure monitor. H60B is published every 15 minutes.
 */

$config = require __DIR__ . '/../config/local.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Schema.php';
require_once __DIR__ . '/../app/H60BRainAnalysisService.php';
require_once __DIR__ . '/../app/GitHubActionsScheduler.php';

date_default_timezone_set((string)($config['app']['timezone'] ?? 'UTC'));
set_time_limit(240);

$cacheBase = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__) . '/storage/weather-map-cache'));
$cacheRoot = rtrim($cacheBase, '/') . '/eumetsat';
if ($cacheBase === '' || $cacheBase[0] !== '/') {
    fwrite(STDERR, "H60B refresh failed: weather-map cache directory must be an absolute path.\n");
    exit(1);
}
if (!is_dir($cacheRoot) && !@mkdir($cacheRoot, 0750, true) && !is_dir($cacheRoot)) {
    fwrite(STDERR, "H60B refresh failed: could not create observation cache directory.\n");
    exit(1);
}

$lock = @fopen($cacheRoot . '/h60b-refresh.lock', 'c');
if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) fclose($lock);
    echo "H60B refresh skipped: previous refresh is still running.\n";
    exit(0);
}

try {
    $pdo = (new Database($config))->pdo();
    migrateDatabase($pdo);

    // GitHub's native schedule can miss events. Use the same configured
    // Actions token as the main monitor to keep the H60B publisher moving.
    // The publisher's workflow_run event then starts the MTG-LI publisher.
    $githubActionsToken = trim((string)($config['github_actions']['token'] ?? ''));
    if ($githubActionsToken !== '') {
        try {
            $dispatchResult = (new GitHubActionsScheduler($githubActionsToken))->ensureH60BPublisherRecent();
            printf("H60B publisher fallback: %s.\n", (string)($dispatchResult['status'] ?? 'unknown'));
        } catch (Throwable $dispatchError) {
            error_log('GaugeIQ H60B publisher fallback failed: ' . $dispatchError->getMessage());
            fwrite(STDERR, "H60B publisher fallback failed; refreshing the latest published observation anyway.\n");
        }
    } else {
        echo "H60B publisher fallback not configured; relying on GitHub's native schedule.\n";
    }

    $enabled = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
    $enabled->execute(['second_location_enabled']);
    $locationIds = (string)$enabled->fetchColumn() === '1' ? [1, 2] : [1];

    $service = new H60BRainAnalysisService($pdo, $config, $cacheRoot);
    foreach ($locationIds as $locationId) {
        $snapshot = $service->refresh($locationId);
        $source = (string)($snapshot['measurement_source'] ?? 'unknown');
        $validAt = (string)($snapshot['native_observation']['valid_at'] ?? '');
        if ($source !== 'native_netcdf' || $validAt === '') {
            throw new RuntimeException("Location {$locationId}: native H60B observation was not available.");
        }
        printf(
            "H60B native observation refreshed: location=%d observed=%s UTC updated=%s UTC.\n",
            $locationId,
            $validAt,
            gmdate('Y-m-d\TH:i:s\Z')
        );
    }
} catch (Throwable $error) {
    error_log('GaugeIQ dedicated H60B refresh failed: ' . $error->getMessage());
    fwrite(STDERR, "H60B refresh failed: " . $error->getMessage() . "\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
