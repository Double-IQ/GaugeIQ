<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/EumetsatRainfallTileRenderer.php';

function assertEumetsatRain(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(255, 255, 204) === null,
    'The zero-rate WMS palette colour must remain transparent.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(227, 244, 192) === 'light',
    'The historical low-intensity palette range must classify as light rain.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(199, 233, 180) === 'moderate',
    'The 2 mm/h palette boundary must classify as moderate rain.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(127, 205, 187) === 'heavy',
    'The 5 mm/h palette boundary must classify as heavy rain.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(65, 182, 196) === 'very_heavy',
    'The 10 mm/h palette boundary must classify as very heavy rain.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(29, 145, 192) === 'extreme',
    'The 15 mm/h palette boundary must classify as extreme rain.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(0, 0, 0) === null,
    'Unknown opaque WMS colours must not be interpreted as rainfall.'
);
assertEumetsatRain(
    EumetsatRainfallTileRenderer::classifySourcePixel(199, 233, 180, 127) === null,
    'Transparent source pixels must remain transparent.'
);

$invalidChannelsRejected = false;
try {
    EumetsatRainfallTileRenderer::classifySourcePixel(-1, 0, 0);
} catch (InvalidArgumentException) {
    $invalidChannelsRejected = true;
}
assertEumetsatRain($invalidChannelsRejected, 'Out-of-range source channels must be rejected.');

if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
    $source = imagecreatetruecolor(2, 1);
    imagealphablending($source, false);
    imagesavealpha($source, true);
    imagesetpixel($source, 0, 0, imagecolorallocatealpha($source, 199, 233, 180, 0));
    imagesetpixel($source, 1, 0, imagecolorallocatealpha($source, 199, 233, 180, 127));
    ob_start();
    imagepng($source);
    $sourcePng = ob_get_clean();
    imagedestroy($source);

    $styledPng = is_string($sourcePng)
        ? EumetsatRainfallTileRenderer::recolourPng($sourcePng)
        : null;
    assertEumetsatRain(is_string($styledPng), 'The historical rainfall WMS PNG recolourer must return a PNG.');
    $styled = imagecreatefromstring($styledPng);
    assertEumetsatRain($styled !== false, 'The recoloured rainfall tile must decode as PNG.');
    $rainPixel = imagecolorsforindex($styled, imagecolorat($styled, 0, 0));
    $clearPixel = imagecolorsforindex($styled, imagecolorat($styled, 1, 0));
    assertEumetsatRain(
        [$rainPixel['red'], $rainPixel['green'], $rainPixel['blue']] === [166, 255, 0],
        'Moderate rainfall must use GaugeIQ historical green styling.'
    );
    assertEumetsatRain((int)$clearPixel['alpha'] === 127, 'Transparent source pixels must remain fully transparent.');
    imagedestroy($styled);
}

echo 'Historical EUMETSAT rainfall tile renderer tests passed.' . PHP_EOL;
