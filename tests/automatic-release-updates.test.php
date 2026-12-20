<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/AutomaticReleaseUpdates.php';

function assertAutomaticUpdates(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE gaugeiq_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');

assertAutomaticUpdates(AutomaticReleaseUpdates::enabled($pdo), 'Missing setting must preserve enabled-by-default behaviour.');

$save = $pdo->prepare('INSERT INTO gaugeiq_settings (key, value) VALUES (?, ?)');
$save->execute(['automatic_release_updates', '0']);
assertAutomaticUpdates(!AutomaticReleaseUpdates::enabled($pdo), 'Disabled setting must prevent scheduled update checks.');

$update = $pdo->prepare('UPDATE gaugeiq_settings SET value = ? WHERE key = ?');
$update->execute(['1', 'automatic_release_updates']);
assertAutomaticUpdates(AutomaticReleaseUpdates::enabled($pdo), 'Enabled setting must allow scheduled update checks.');

echo "Automatic release update setting tests passed.\n";

// The release installer must invalidate PHP's opcode cache after replacing
// application files, otherwise shared hosting can keep reporting the old version.
$updaterSource = (string)file_get_contents(__DIR__ . '/../app/GaugeIQUpdater.php');
$monitorSource = (string)file_get_contents(__DIR__ . '/../cron/check-pressure.php');
assertAutomaticUpdates(
    str_contains($updaterSource, '$this->invalidateOpcache();') &&
    str_contains($updaterSource, 'opcache_reset') &&
    str_contains($updaterSource, "'/app/Version.php'"),
    'A successful release install must reset OPcache and target the installed version file.'
);
assertAutomaticUpdates(
    str_contains($monitorSource, "require_once __DIR__ . '/update-release.php';"),
    'The existing scheduled check-pressure cron must invoke the automatic release installer.'
);

