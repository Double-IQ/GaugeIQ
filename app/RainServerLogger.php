<?php
declare(strict_types=1);

/** Append structured rain-server diagnostics to GaugeIQ's visible logs folder. */
final class RainServerLogger
{
    public static function log(string $event, array $context = []): void
    {
        $directory = dirname(__DIR__) . '/storage/logs';
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            error_log('GaugeIQ rain-server logger could not create storage/logs.');
            return;
        }
        $line = json_encode([
            'loggedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'event' => $event,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($line) ||
            @file_put_contents($directory . '/rain-server.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            error_log('GaugeIQ rain-server logger could not append storage/logs/rain-server.log.');
        }
    }
}
