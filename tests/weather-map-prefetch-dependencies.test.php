<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$script = $root . '/cron/prefetch-eumetsat-observations.php';
$source = file_get_contents($script);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
}
$bootstrapEnd = strpos($source, '$pdo =');
if ($bootstrapEnd === false) {
    throw new RuntimeException('Could not locate the EUMETSAT prefetch bootstrap boundary.');
}
$bootstrap = substr($source, 0, $bootstrapEnd);
preg_match_all("/require_once __DIR__ \\. '([^']+)'/", $bootstrap, $matches);
foreach ($matches[1] ?? [] as $relativePath) {
    $dependency = dirname($script) . '/' . $relativePath;
    if (!is_file($dependency)) {
        throw new RuntimeException('EUMETSAT prefetch bootstrap dependency is missing: ' . $relativePath);
    }
}
echo "EUMETSAT prefetch bootstrap dependencies are present.\\n";
