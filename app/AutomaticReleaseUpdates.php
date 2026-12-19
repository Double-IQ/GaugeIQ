<?php
declare(strict_types=1);

/**
 * Shared setting reader for the scheduled release updater.
 * A missing setting preserves the existing enabled-by-default behaviour.
 */
final class AutomaticReleaseUpdates
{
    public static function enabled(PDO $pdo): bool
    {
        $stmt = $pdo->prepare("SELECT value FROM gaugeiq_settings WHERE `key` = ? LIMIT 1");
        $stmt->execute(['automatic_release_updates']);
        $value = $stmt->fetchColumn();
        return $value === false || (string)$value !== '0';
    }
}
