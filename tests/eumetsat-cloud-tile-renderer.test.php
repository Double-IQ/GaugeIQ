<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/EumetsatCloudTileRenderer.php';

function assertCloudTileRenderer(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (!function_exists('imagecreatefromstring')) {
    echo "EUMETSAT cloud tile renderer test skipped: GD is unavailable." . PHP_EOL;
    exit(0);
}

$mask = str_repeat("\0", EumetsatCloudTileRenderer::MASK_BYTES);
$mask[0] = "\1";
$mask[1] = "\2";
$png = EumetsatCloudTileRenderer::maskToPng($mask);
assertCloudTileRenderer(is_string($png), 'A valid native cloud mask must render to PNG.');
$image = imagecreatefromstring($png);
assertCloudTileRenderer($image !== false, 'The rendered cloud PNG must be readable.');
assertCloudTileRenderer(imagesx($image) === 1024 && imagesy($image) === 1024, 'Native cloud PNGs must remain 1024px.');
$clear = imagecolorsforindex($image, imagecolorat($image, 0, 0));
$cloud = imagecolorsforindex($image, imagecolorat($image, 1, 0));
$transparent = imagecolorsforindex($image, imagecolorat($image, 2, 0));
assertCloudTileRenderer($clear['blue'] === 255 && $clear['alpha'] === 0, 'Cloud-free pixels must use the transparent blue source class.');
assertCloudTileRenderer($cloud['red'] === 255 && $cloud['alpha'] === 0, 'Cloud pixels must use the red source class.');
assertCloudTileRenderer($transparent['alpha'] === 127, 'Invalid and low-quality pixels must remain fully transparent.');
imagedestroy($image);

assertCloudTileRenderer(EumetsatCloudTileRenderer::maskToPng('short') === null, 'Wrong-sized masks must fail closed.');
$invalidMask = str_repeat("\0", EumetsatCloudTileRenderer::MASK_BYTES);
$invalidMask[123] = "\3";
assertCloudTileRenderer(EumetsatCloudTileRenderer::maskToPng($invalidMask) === null, 'Unknown mask classes must fail closed.');

$prefetchSource = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
assertCloudTileRenderer(is_string($prefetchSource), 'Cloud prefetch source must be readable for style regression checks.');
assertCloudTileRenderer(!str_contains($prefetchSource, '$nightBlend') && !str_contains($prefetchSource, '$nightGrey') && !str_contains($prefetchSource, '$solarElevation'), 'Cloud rendering must not apply solar-elevation-based nighttime brightness treatment.');
assertCloudTileRenderer(str_contains($prefetchSource, '$red = (float)$sat[\'red\'];') && str_contains($prefetchSource, '$green = (float)$sat[\'green\'];') && str_contains($prefetchSource, '$blue = (float)$sat[\'blue\'];'), 'Cloud pixels must retain the original Natural Colour RGB channels.');
echo "EUMETSAT native cloud mask and unmodified Natural Colour RGB checks passed." . PHP_EOL;
