<?php
declare(strict_types=1);

/**
 * Validates a complete, previously published WMS rainfall tile footprint.
 * A fallback must never be advertised from a timestamp alone.
 */
final class EumetsatRainfallTileSet
{
    /**
     * @param list<string> $paths Expected tile paths for the selected region/frame.
     */
    public static function isComplete(array $paths, string $observationTime, int $expectedPixels = 1024): bool
    {
        if ($paths === [] || trim($observationTime) === '' || $expectedPixels < 1) return false;

        foreach ($paths as $path) {
            if (!is_string($path) || $path === '' || !is_file($path)) return false;
            clearstatcache(true, $path);
            if ((int)(filesize($path) ?: 0) <= 8 ||
                file_get_contents($path, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n") return false;
            $size = @getimagesize($path);
            if (!is_array($size) || (int)$size[0] !== $expectedPixels ||
                (int)$size[1] !== $expectedPixels) return false;

            $marker = $path . '.precip-colour-v2';
            if (!is_file($marker) ||
                trim((string)@file_get_contents($marker)) !== 'wms-v2:' . $observationTime) return false;
        }

        return true;
    }
}
