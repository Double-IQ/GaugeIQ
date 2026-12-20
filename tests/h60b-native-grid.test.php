<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BNativeGrid.php';

function assertNativeGrid(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$timestamp = strtotime('2026-12-17T16:15:00Z');

if (function_exists('imagecreatefromstring')) {
    $renderPath = sys_get_temp_dir() . '/gaugeiq-h60b-render-' . bin2hex(random_bytes(5)) . '.gz';
    $renderRecords = [
        [-30.0, 20.0, 0.1999, 100.0],
        [-40.0, 40.0, 0.2, 100.0],
        [-50.0, 50.0, 5.0, -1.0],
    ];
    $renderStream = gzopen($renderPath, 'wb9');
    if ($renderStream === false) throw new RuntimeException('Could not create native H60B tile fixture.');
    gzwrite($renderStream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', count($renderRecords)));
    foreach ($renderRecords as $record) {
        gzwrite($renderStream, pack('g4', $record[0], $record[1], $record[2], $record[3]));
    }
    gzclose($renderStream);

    try {
        $tiles = H60BNativeGrid::renderTiles(
            $renderPath,
            [['z' => 2, 'x' => 2, 'y' => 2]],
            2,
            256
        );
        assertNativeGrid(isset($tiles['2/2/2']), 'Native NetCDF tile renderer did not return the requested tile.');
        $image = imagecreatefromstring($tiles['2/2/2']);
        assertNativeGrid($image !== false, 'Native NetCDF tile renderer returned an invalid PNG.');
        $painted = [];
        for ($py = 0; $py < imagesy($image); $py++) {
            for ($px = 0; $px < imagesx($image); $px++) {
                $pixel = imagecolorsforindex($image, imagecolorat($image, $px, $py));
                if ((int)$pixel['alpha'] < 127) {
                    $painted[] = [$pixel['red'], $pixel['green'], $pixel['blue']];
                }
            }
        }
        imagedestroy($image);
        assertNativeGrid(count($painted) === 1, 'Only the exact-threshold valid native rainfall cell should be painted.');
        assertNativeGrid($painted[0] === [0, 229, 255], 'Exactly 0.2 mm/h must render as the GaugeIQ light-rain colour.');
    } finally {
        @unlink($renderPath);
    }
}


echo "Native H60B Satellite View tile renderer tests passed.\\n";
