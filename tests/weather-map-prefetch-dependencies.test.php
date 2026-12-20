<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$script = $root . '/cron/prefetch-eumetsat-observations.php';
$source = file_get_contents($script);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
preg_match_all("/require_once __DIR__ \. '([^']+)'/", $source, $matches);
preg_match_all("/require_once __DIR__ \\. \\. '([^']+)'/", $source, $matches);
foreach ($matches[1] ?? [] as $relativePath) {
    $dependency = dirname($script) . '/' . $relativePath;
    if (!is_file($dependency)) {
        throw new RuntimeException('EUMETSAT prefetch dependency is missing: ' . $relativePath);
    }
}
echo "EUMETSAT prefetch dependencies are present.\n";
