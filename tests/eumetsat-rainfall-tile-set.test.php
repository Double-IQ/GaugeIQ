<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/EumetsatRainfallTileSet.php';

function assertRainTileSet(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/gaugeiq-rain-fallback-' . bin2hex(random_bytes(5));
if (!mkdir($root, 0700, true)) throw new RuntimeException('Could not create rainfall tile-set test directory.');
try {
    $observation = '2026-12-26T10:00:00Z';
$parsedObservation = DateTimeImmutable::createFromFormat('!Y-m-d\\\\TH:i:s\\\\Z', $observation, new DateTimeZone('UTC'));
assertRainTileSet($parsedObservation instanceof DateTimeImmutable && $parsedObservation->format('Y-m-d\\\\TH:i:s\\\\Z') === $observation,
    'Rainfall fallback timestamps must parse using the same literal UTC format as the prefetch pipeline.');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=', true);
    if (!is_string($png)) throw new RuntimeException('Could not decode test PNG.');
    $first = $root . '/0.png';
    $second = $root . '/1.png';
    foreach ([$first, $second] as $path) {
        file_put_contents($path, $png);
        file_put_contents($path . '.precip-colour-v2', 'wms-v2:' . $observation);
    }

    assertRainTileSet(EumetsatRainfallTileSet::isComplete([$first, $second], $observation, 1),
        'A complete cached WMS tile set with matching provenance should be accepted.');
    assertRainTileSet(!EumetsatRainfallTileSet::isComplete([$first, $root . '/missing.png'], $observation, 1),
        'A fallback with a missing tile must be rejected.');
    file_put_contents($second . '.precip-colour-v2', 'wms-v2:2026-12-26T09:00:00Z');
    assertRainTileSet(!EumetsatRainfallTileSet::isComplete([$first, $second], $observation, 1),
        'A fallback with mismatched observation provenance must be rejected.');
    assertRainTileSet(!EumetsatRainfallTileSet::isComplete([], $observation, 1),
        'An empty tile footprint must be rejected.');
} finally {
    foreach ([$first ?? '', $second ?? ''] as $path) {
        if ($path !== '') { @unlink($path . '.precip-colour-v2'); @unlink($path); }
    }
    @rmdir($root);
}

echo 'Cached rainfall fallback tile-set tests passed.' . PHP_EOL;
