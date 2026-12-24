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
chmod($root . '/app/example.php', 0751);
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
assertReleaseUpdater((fileperms($root . '/app/example.php') & 0777) === 0751, 'Rollback did not restore the original file permissions.');
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/config/local.php'), 'keep'), 'Local configuration was modified.');
assertReleaseUpdater(str_contains((string)file_get_contents($root . '/storage/user-data.json'), 'true'), 'Persistent storage was modified.');

$unsafePath = $work . '/unsafe.zip';
$zip = new ZipArchive();
$zip->open($unsafePath, ZipArchive::CREATE);
assertReleaseUpdater($zip->addFromString('../outside.php', '<?php') === true, 'Could not create unsafe ZIP fixture.');
$zip->close();
$rejected = false;
try {
    $extract->invoke($updater, $unsafePath, $stage, '2.3.4');
} catch (Throwable) {
    $rejected = true;
}
assertReleaseUpdater($rejected, 'ZIP path traversal was not rejected.');

$lockPath = $root . '/storage/update-work/install.lock';
$lockHandle = fopen($lockPath, 'c');
assertReleaseUpdater(is_resource($lockHandle) && flock($lockHandle, LOCK_EX | LOCK_NB), 'Could not acquire updater lock fixture.');
$locked = false;
try {
    $updater->install(['version' => '9.9.9']);
} catch (RuntimeException $error) {
    $locked = str_contains($error->getMessage(), 'already running');
}
flock($lockHandle, LOCK_UN);
fclose($lockHandle);
assertReleaseUpdater($locked, 'A concurrent manual/automatic installation was not blocked.');

$removeTree = new ReflectionMethod($updater, 'removeTree');
$removeTree->setAccessible(true);
$removeTree->invoke($updater, $root);

echo "GaugeIQ release updater tests passed.\n";
