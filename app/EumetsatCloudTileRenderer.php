<?php
declare(strict_types=1);

final class EumetsatCloudTileRenderer
{
    public const TILE_SIZE = 1024;
    public const MASK_BYTES = self::TILE_SIZE * self::TILE_SIZE;

    /**
     * Convert the native FCI CLM byte mask into the source-colour PNG expected
     * by the existing cloud/RGB recolouring pipeline.
     *
     * 0 = invalid/transparent, 1 = clear/blue, 2 = cloud/red.
     */
    public static function maskToPng(string $mask): ?string
    {
        if (strlen($mask) !== self::MASK_BYTES ||
            !function_exists('imagecreate') ||
            !function_exists('imagesetpixel') ||
            !function_exists('imagepng')) {
            return null;
        }

        $image = imagecreate(self::TILE_SIZE, self::TILE_SIZE);
        if ($image === false) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        $clear = imagecolorallocatealpha($image, 0, 0, 255, 0);
        $cloud = imagecolorallocatealpha($image, 255, 0, 0, 0);
        if ($transparent === false || $clear === false || $cloud === false) {
            imagedestroy($image);
            return null;
        }
        imagecolortransparent($image, $transparent);

        for ($index = 0; $index < self::MASK_BYTES; $index++) {
            $value = ord($mask[$index]);
            $colour = match ($value) {
                0 => $transparent,
                1 => $clear,
                2 => $cloud,
                default => null,
            };
            if ($colour === null ||
                !imagesetpixel(
                    $image,
                    $index % self::TILE_SIZE,
                    intdiv($index, self::TILE_SIZE),
                    $colour
                )) {
                imagedestroy($image);
                return null;
            }
        }

        ob_start();
        $written = imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        if (!$written || !is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return null;
        }
        return $png;
    }
}
