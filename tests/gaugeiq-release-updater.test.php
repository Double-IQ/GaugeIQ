<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/GaugeIQReleaseUpdater.php';

function assertReleaseUpdater(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (!class_exists(ZipArchive::class)) {
    throw new RuntimeException('ZIP extension is required for updater tests.');
}

$root = sys_get_temp_dir() . '/gaugeiq-release-updater-' . bin2hex(random_bytes(5));
$work = $root . '/storage/update-work/test-transaction';
$stage = $work . '/stage';
$rollback = $work . '/rollback';
mkdir($root . '/app', 0750, true);
mkdir($root . '/config', 0750, true);
mkdir($root . '/storage', 0750, true);
mkdir($stage, 0700, true);
mkdir($rollback, 0700, true);
file_put_contents($root . '/app/example.php', "<?php return 'old';");
file_put_contents($root . '/config/local.php', "<?php return ['secret' => 'keep'];");
file_put_contents($root . '/storage/user-data.json', '{"keep":true}');

$updater = new GaugeIQReleaseUpdater($root);
$extract = new ReflectionMethod($updater, 'extractAndValidate');
$extract->setAccessible(true);
$apply = new ReflectionMethod($updater, 'applyTransaction');
$apply->setAccessible(true);
$rollbackMethod = new ReflectionMethod($updater, 'rollbackJournal');
$rollbackMethod->setAccessible(true);

$zipPath = $work . '/fixture.zip';
$zip = new ZipArchive();
assertReleaseUpdater($zip->open($zipPath, ZipArchive::CREATE) === true, 'Could not create valid fixture ZIP.');
$zip->addFromString('GaugeIQ-2.3.4/app/Version.php', "<?php\ndeclare(strict_types=1);\nfinal class GaugeIQVersion { public const VERSION = '2.3.4'; }\n");
$zip->addFromString('GaugeIQ-2.3.4/app/example.php', "<?php return 'new';");
$zip->addFromString('GaugeIQ-2.3.4/config/local.php', "<?php return ['secret' => 'overwrite'];");
$zip->addFromString('GaugeIQ-2.3.4/storage/user-data.json', '{"keep":false}');
$zip->addFromString('GaugeIQ-2.3.4/vendor/autoload.php', "<?php // fixture");
$zip->close();

$files = $extract->invoke($updater, $zipPath, $stage, '2.3.4');
assertReleaseUpdater(isset($files['app/example.php']), 'Application file was not staged.');
assertReleaseUpdater(!isset($files['config/local.php']), 'Local configuration must be excluded.');
assertReleaseUpdater(!isset($files['storage/user-data.json']), 'Persistent storage must be excluded.');

$journal = $work . '/journal.json';
$apply->invoke($updater, ['app/example.php' => $files['app/example.php']], $rollback, $journal);
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/app/example.php'), "'new'"), 'New application file was not activated.');
$rollbackMethod->invoke($updater, $journal, $rollback);
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/app/example.php'), "'old'"), 'Rollback did not restore the previous file.');
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/config/local.php'), 'keep'), 'Local configuration was modified.');
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/storage/user-data.json'), 'true'), 'Persistent storage was modified.');

$unsafePath = $work . '/unsafe.zip';
$zip = new ZipArchive();
$zip->open($unsafePath, ZipArchive::CREATE);
$zip->addFromString('../outside.php', '<?php');
$zip->close();
$rejected = false;
try {
    $extract->invoke($updater, $unsafePath, $stage, '2.3.4');
} catch (Throwable) {
    $rejected = true;
}
assertReleaseUpdater($rejected, 'ZIP path traversal was not rejected.');

echo "GaugeIQ release updater tests passed.\n";
