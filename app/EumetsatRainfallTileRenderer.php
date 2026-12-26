<?php
declare(strict_types=1);

/**
 * Recolour EUMETSAT's historical satellite-image precipitation WMS tiles.
 *
 * This intentionally contains only source-palette classification and PNG
 * styling. It does not decode H60B NetCDF, infer rainfall from other layers,
 * or provide radar/nowcast intelligence.
 */
final class EumetsatRainfallTileRenderer
{
    private const SOURCE_PALETTE = [
        [0.0, [255, 255, 204]],
        [2.0, [199, 233, 180]],
        [5.0, [127, 205, 187]],
        [10.0, [65, 182, 196]],
        [15.0, [29, 145, 192]],
        [20.0, [34, 94, 168]],
        [30.0, [37, 52, 148]],
        [50.0, [8, 29, 88]],
    ];

    /**
     * Classify an opaque source-palette pixel using the historical GaugeIQ
     * H60B WMS colour ramp. Rates below 0.2 mm/h and unknown colours are clear.
     */
    public static function classifySourcePixel(int $red, int $green, int $blue, int $alpha = 0): ?string
    {
        if ($alpha >= 127) return null;
        foreach ([$red, $green, $blue, $alpha] as $channel) {
            if ($channel < 0 || $channel > 255) {
                throw new InvalidArgumentException('EUMETSAT rainfall pixel channels must be between 0 and 255.');
            }
        }

        $rgb = [(float)$red, (float)$green, (float)$blue];
        $bestError = INF;
        $estimatedRate = 0.0;
        $palette = self::SOURCE_PALETTE;

        for ($index = 0, $last = count($palette) - 1; $index < $last; $index++) {
            [$valueA, $colourA] = $palette[$index];
            [$valueB, $colourB] = $palette[$index + 1];
            $delta = [
                $colourB[0] - $colourA[0],
                $colourB[1] - $colourA[1],
                $colourB[2] - $colourA[2],
            ];
            $denominator = ($delta[0] ** 2) + ($delta[1] ** 2) + ($delta[2] ** 2);
            $fraction = $denominator > 0.0
                ? (($rgb[0] - $colourA[0]) * $delta[0] +
                    ($rgb[1] - $colourA[1]) * $delta[1] +
                    ($rgb[2] - $colourA[2]) * $delta[2]) / $denominator
                : 0.0;
            $fraction = max(0.0, min(1.0, $fraction));
            $projected = [
                $colourA[0] + $fraction * $delta[0],
                $colourA[1] + $fraction * $delta[1],
                $colourA[2] + $fraction * $delta[2],
            ];
            $error = (($rgb[0] - $projected[0]) ** 2) +
                (($rgb[1] - $projected[1]) ** 2) +
                (($rgb[2] - $projected[2]) ** 2);
            if ($error < $bestError) {
                $bestError = $error;
                $estimatedRate = $valueA + $fraction * ($valueB - $valueA);
            }
        }

        if ($bestError > 1800.0 || $estimatedRate < 0.2) return null;

        return match (true) {
            $estimatedRate <= 1.0 => 'light',
            $estimatedRate <= 2.0 => 'moderate',
            $estimatedRate <= 5.0 => 'heavy',
            $estimatedRate <= 10.0 => 'very_heavy',
            default => 'extreme',
        };
    }

    /**
     * Convert one source WMS PNG into GaugeIQ's transparent rainfall overlay.
     * The original source bytes are never modified.
     */
    public static function recolourPng(string $png): ?string
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) return null;
        $source = @imagecreatefromstring($png);
        if ($source === false) return null;

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width < 1 || $height < 1) {
            imagedestroy($source);
            return null;
        }

        $colours = [
            'light' => [0, 229, 255],
            'moderate' => [166, 255, 0],
            'heavy' => [255, 140, 0],
            'very_heavy' => [255, 208, 0],
            'extreme' => [255, 48, 48],
        ];
        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorsforindex($source, imagecolorat($source, $x, $y));
                $intensity = self::classifySourcePixel(
                    (int)$pixel['red'],
                    (int)$pixel['green'],
                    (int)$pixel['blue'],
                    (int)$pixel['alpha']
                );
                if ($intensity === null) continue;
                [$red, $green, $blue] = $colours[$intensity];
                imagesetpixel(
                    $target,
                    $x,
                    $y,
                    imagecolorallocatealpha($target, $red, $green, $blue, (int)$pixel['alpha'])
                );
            }
        }

        ob_start();
        $written = imagepng($target);
        $result = ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);
        return $written && is_string($result) && str_starts_with($result, "\x89PNG\r\n\x1a\n")
            ? $result
            : null;
    }
}
