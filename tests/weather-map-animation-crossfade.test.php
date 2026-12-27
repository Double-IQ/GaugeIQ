<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/public/js/weather-map.js');
if (!is_string($source)) {
    throw new RuntimeException('Could not read the weather-map animation module.');
}

$required = [
    'const ANIMATION_FRAME_INTERVAL_MS = 3000;',
    'const ANIMATION_CROSSFADE_RATIO = 0.3;',
    'const ANIMATION_CROSSFADE_MS = Math.round(ANIMATION_FRAME_INTERVAL_MS * ANIMATION_CROSSFADE_RATIO);',
    'function showFrame(index, transitionDuration = 0, previousIndex = null)',
    'const isCrossfadeLayer = transitionDuration > 0 && (visible || fadingOut);',
    'duration: isCrossfadeLayer ? transitionDuration : 0,',
    'showFrame(animationCurrentFrame, ANIMATION_CROSSFADE_MS, previousIndex);',
    '}, ANIMATION_FRAME_INTERVAL_MS);',
];
foreach ($required as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException('The 30% satellite frame crossfade is incomplete: ' . $fragment);
    }
}

if (!str_contains($source, 'const targetOpacity = fadingOut ? 0 : item.currentOpacity;')) {
    throw new RuntimeException('The outgoing satellite frame must fade to zero opacity.');
}

echo "Weather-map 30% incoming/outgoing frame crossfade checks passed.\n";
