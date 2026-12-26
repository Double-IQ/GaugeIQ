<?php
declare(strict_types=1);

/**
 * Run a Python-free observed-feed worker from an existing cPanel CLI cron.
 * Worker failures are reported but never abort the parent monitoring/prefetch job.
 */
final class ObservedFeedWorkerRunner
{
    public static function run(string $projectRoot, string $script, string $label): bool
    {
        $root = realpath($projectRoot);
        $path = realpath($script);
        if ($root === false || $path === false ||
            !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) ||
            !is_file($path)) {
            fwrite(STDERR, "GaugeIQ {$label} worker skipped: worker script is missing or outside the project.\n");
            return false;
        }
        if (!function_exists('proc_open')) {
            fwrite(STDERR, "GaugeIQ {$label} worker unavailable: PHP proc_open is disabled.\n");
            return false;
        }

        $process = @proc_open(
            ['/bin/bash', $path],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', 'php://stdout', 'w'],
                2 => ['file', 'php://stderr', 'w'],
            ],
            $pipes,
            $root
        );
        if (!is_resource($process)) {
            fwrite(STDERR, "GaugeIQ {$label} worker could not be started.\n");
            return false;
        }
        $status = proc_close($process);
        if ($status !== 0) {
            fwrite(STDERR, "GaugeIQ {$label} native refresh failed with exit code {$status}; existing published data is retained.\n");
            return false;
        }
        return true;
    }

    /**
     * Start all requested feed workers before waiting for any one of them.
     * Each worker has its own lock, status file and publication lifecycle.
     *
     * @param array<int, array{script:string,label:string}> $workers
     * @return array<string, bool>
     */
    public static function runMany(string $projectRoot, array $workers): array
    {
        $root = realpath($projectRoot);
        if ($root === false) {
            fwrite(STDERR, "GaugeIQ observed-feed workers skipped: project root is unavailable.\\n");
            return [];
        }
        if (!function_exists('proc_open')) {
            foreach ($workers as $worker) {
                $label = (string)($worker['label'] ?? 'observed feed');
                fwrite(STDERR, "GaugeIQ {$label} worker unavailable: PHP proc_open is disabled.\\n");
            }
            return [];
        }

        $running = [];
        $results = [];
        foreach ($workers as $worker) {
            $label = trim((string)($worker['label'] ?? 'observed feed'));
            $script = (string)($worker['script'] ?? '');
            $path = $script !== '' ? realpath($script) : false;
            if ($label === '' || $path === false ||
                !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) ||
                !is_file($path)) {
                fwrite(STDERR, "GaugeIQ {$label} worker skipped: worker script is missing or outside the project.\\n");
                if ($label !== '') $results[$label] = false;
                continue;
            }

            $process = @proc_open(
                ['/bin/bash', $path],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', 'php://stdout', 'w'],
                    2 => ['file', 'php://stderr', 'w'],
                ],
                $pipes,
                $root
            );
            if (!is_resource($process)) {
                fwrite(STDERR, "GaugeIQ {$label} worker could not be started.\\n");
                $results[$label] = false;
                continue;
            }
            $running[$label] = $process;
        }

        foreach ($running as $label => $process) {
            $status = proc_close($process);
            if ($status !== 0) {
                fwrite(STDERR, "GaugeIQ {$label} native refresh failed with exit code {$status}; existing published data is retained.\\n");
                $results[$label] = false;
            } else {
                $results[$label] = true;
            }
        }
        return $results;
    }
}
