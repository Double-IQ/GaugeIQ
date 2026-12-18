<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BNativeGrid.php';

function assertNativeGrid(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$path = sys_get_temp_dir() . '/gaugeiq-h60b-' . bin2hex(random_bytes(5)) . '.gz';
$timestamp = strtotime('2026-12-17T16:15:00Z');
$records = [
    [-32.99012, 27.95183, 6.6, 30.0],
    [-33.20, 28.10, 0.5, 80.0],
];
$stream = gzopen($path, 'wb9');
if ($stream === false) throw new RuntimeException('Could not create native H60B test fixture.');
gzwrite($stream, 'GIQH60B1' . pack('P', $timestamp) . pack('V', count($records)));
foreach ($records as $record) {
    gzwrite($stream, pack('g4', $record[0], $record[1], $record[2], $record[3]));
}
gzclose($stream);

try {
    $result = H60BNativeGrid::nearestWetPixels(
        $path,
        [1 => ['latitude' => -32.9870, 'longitude' => 27.9325]],
        50.0
    );
    $sample = $result[1];
    $nearest = $sample['nearest_wet_pixel'];
    assertNativeGrid($sample['observation_time'] === '2026-12-17T16:15:00+00:00', 'Native observation timestamp was not decoded.');
    assertNativeGrid($sample['wet_pixel_count_global'] === 2, 'Native wet-pixel count was not decoded.');
    assertNativeGrid($sample['wet_pixels_within_radius'] === 2, 'Nearby wet-pixel count is incorrect.');
    assertNativeGrid(abs($nearest['rainfall_mm_per_hour'] - 6.6) < 0.01, 'Native rainfall rate was not preserved.');
    assertNativeGrid(abs($nearest['quality_index_percent'] - 30.0) < 0.01, 'Native qind quality was not preserved.');
    assertNativeGrid($nearest['distance_km'] > 1.0 && $nearest['distance_km'] < 3.0, 'Nearest native pixel distance is incorrect.');
    assertNativeGrid(count($sample['radar_pixels']) === 2, 'Full local native precipitation field was not retained for radar rendering.');
    assertNativeGrid($sample['radar_pixels'][0]['intensity'] === 'very_heavy', 'Native radar pixel intensity band is incorrect.');
    assertNativeGrid($sample['radar_pixels'][0]['quality_index_percent'] === 30.0, 'Native radar pixel quality was not retained.');
} finally {
    @unlink($path);
}

echo "Native H60B grid reader tests passed.\n";
