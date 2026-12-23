<?php
declare(strict_types=1);

// Release downloads and directory activation can take longer than the default
// shared-hosting PHP request limit. Keep the updater alive even if the browser
// temporarily disconnects while the installation is running.
@set_time_limit(0);
@ini_set('max_execution_time', '0');
ignore_user_abort(true);

$updateLogDirectory = dirname(__DIR__) . '/storage/update';
if (!is_dir($updateLogDirectory)) {
    @mkdir($updateLogDirectory, 0750, true);
}
$updateLogFile = $updateLogDirectory . '/manual-update.log';

// Record fatal shutdowns too: a fatal error bypasses the normal catch block
// and otherwise leaves the browser with only a generic invalid-response error.
register_shutdown_function(static function () use ($updateLogFile): void {
    $lastError = error_get_last();
    if (!is_array($lastError) || !in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    @file_put_contents(
        $updateLogFile,
        '[' . date('c') . '] FATAL ' . ($lastError['message'] ?? 'Unknown fatal error') .
        ' in ' . ($lastError['file'] ?? 'unknown file') . ':' . ($lastError['line'] ?? 0) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
});

require_once __DIR__ . '/../app/AdminAuth.php';
require_once __DIR__ . '/../app/GaugeIQUpdater.php';
require_once __DIR__ . '/../app/Version.php';

AdminAuth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !AdminAuth::verifyCsrf((string)($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    exit('Invalid update request.');
}

$version = trim((string)($_POST['version'] ?? ''));
if ($version === '') {
    header('Location: admin.php?update_error=1');
    exit;
}

try {
    $updater = new GaugeIQUpdater(dirname(__DIR__));
    @file_put_contents($updateLogFile, '[' . date('c') . '] Update request started for ' . $version . PHP_EOL, FILE_APPEND | LOCK_EX);
    $result = $updater->installRelease($version);
    @file_put_contents($updateLogFile, '[' . date('c') . '] Update completed successfully: ' . $result['version'] . PHP_EOL, FILE_APPEND | LOCK_EX);
    header('Location: admin.php?updated=' . rawurlencode($result['version']));
    exit;
} catch (Throwable $e) {
    $logEntry = '[' . date('c') . '] ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
    $logged = @file_put_contents($updateLogFile, $logEntry, FILE_APPEND | LOCK_EX);
    if ($logged === false) { error_log('GaugeIQ update failed: ' . $e->getMessage()); }
    header('Location: admin.php?update_error=1');
    exit;
}
