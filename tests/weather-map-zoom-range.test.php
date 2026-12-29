<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
if (!is_string($source)) {
    throw new RuntimeException('Could not read weather-map client source.');
}
if (!str_contains($source, 'zoom: savedMapZoom,') ||
    !str_contains($source, 'minZoom: 2,') ||
    !str_contains($source, 'maxZoom: 4,')) {
    throw new RuntimeException('The weather map must preserve the saved zoom within its intended 2–4 range.');
}
if (preg_match('/zoom:\s*savedMapZoom,\s*minZoom:\s*2,\s*maxZoom:\s*2,/', $source)) {
    throw new RuntimeException('The weather map must not clamp the saved zoom to level 2.');
}
echo "Weather map zoom range tests passed.\n";
