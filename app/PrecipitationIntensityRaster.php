<?php
declare(strict_types=1);

/**
 * Converts the rendered EUMETSAT H60B WMS colour ramp into a compact
 * little-endian float32 sidecar. These are palette-decoded mm/h estimates,
 * not native H60B NetCDF samples. Transparent pixels are stored as -1.0.
 */
final class PrecipitationIntensityRaster
{
    private const WIDTH = 256;
    private const HEIGHT = 256;
    private const BYTES_PER_PIXEL = 4;

    /** @return string Little-endian float32 values, row-major, -1.0 for no-data. */
    public static function decodePng(string $png): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('GD is required to decode H60B precipitation tiles.');
        }
        $image = @imagecreatefromstring($png);
        if ($image === false) {
            throw new RuntimeException('H60B source tile is not a readable image.');
        }
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width !== self::WIDTH || $height !== self::HEIGHT) {
            imagedestroy($image);
            throw new RuntimeException('H60B source tile must be 256 by 256 pixels.');
        }

        // H60B legend anchors (mm/h) used by the EUMETSAT WMS colour ramp.
        // Projection onto each RGB segment estimates the continuous rate.
        $anchors = [
            [0.0, [255, 255, 204]],
            [2.0, [199, 233, 180]],
            [5.0, [127, 205, 187]],
            [10.0, [65, 182, 196]],
            [15.0, [29, 145, 192]],
            [20.0, [34, 94, 168]],
            [30.0, [37, 52, 148]],
            [50.0, [8, 29, 88]],
        ];

        $values = '';
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                if ((int)$pixel['alpha'] >= 127) {
                    $values .= pack('g', -1.0);
                    continue;
                }

                $rgb = [(float)$pixel['red'], (float)$pixel['green'], (float)$pixel['blue']];
                $bestError = INF;
                $rate = 0.0;
                for ($i = 0, $last = count($anchors) - 1; $i < $last; $i++) {
                    [$v0, $c0] = $anchors[$i];
                    [$v1, $c1] = $anchors[$i + 1];
                    $d = [$c1[0] - $c0[0], $c1[1] - $c0[1], $c1[2] - $c0[2]];
                    $denominator = $d[0] ** 2 + $d[1] ** 2 + $d[2] ** 2;
                    $t = $denominator > 0
                        ? (($rgb[0] - $c0[0]) * $d[0] + ($rgb[1] - $c0[1]) * $d[1] + ($rgb[2] - $c0[2]) * $d[2]) / $denominator
                        : 0.0;
                    $t = max(0.0, min(1.0, $t));
                    $projected = [
                        $c0[0] + $t * $d[0],
                        $c0[1] + $t * $d[1],
                        $c0[2] + $t * $d[2],
                    ];
                    $error = ($rgb[0] - $projected[0]) ** 2
                        + ($rgb[1] - $projected[1]) ** 2
                        + ($rgb[2] - $projected[2]) ** 2;
                    if ($error < $bestError) {
                        $bestError = $error;
                        $rate = $v0 + $t * ($v1 - $v0);
                    }
                }
                $values .= pack('g', max(0.0, min(50.0, $rate)));
            }
        }
        imagedestroy($image);
        if (strlen($values) !== self::WIDTH * self::HEIGHT * self::BYTES_PER_PIXEL) {
            throw new RuntimeException('H60B numerical raster has an unexpected byte length.');
        }
        return $values;
    }

    public static function isValidSidecar(string $path): bool
    {
        return is_file($path) && (int)filesize($path) ===
            self::WIDTH * self::HEIGHT * self::BYTES_PER_PIXEL;
    }
}
