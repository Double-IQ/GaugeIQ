<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/H60BRainIntelligence.php';

function assertH60BRain(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$paletteCases = [
    [[255, 255, 204], 'light'],
    [[199, 233, 180], 'moderate'],
    [[127, 205, 187], 'heavy'],
    [[65, 182, 196], 'very_heavy'],
    [[8, 29, 88], 'extreme'],
];
foreach ($paletteCases as [$rgb, $expected]) {
    $actual = H60BRainIntelligence::classifySourcePixel($rgb[0], $rgb[1], $rgb[2]);
    assertH60BRain($actual === $expected, 'H60B source palette category did not match ' . $expected . '.');
}
assertH60BRain(
    H60BRainIntelligence::classifySourcePixel(255, 255, 204, 127) === null,
    'Transparent H60B pixels must not be classified as precipitation.'
);

$eastLondon = H60BRainIntelligence::tilePixelToCoordinates(2, 2, 2, 512, 512, 1024, 1024);
assertH60BRain($eastLondon['longitude'] > 0.0 && $eastLondon['longitude'] < 90.0, 'XYZ pixel longitude is outside its expected tile.');
assertH60BRain($eastLondon['latitude'] > -66.6 && $eastLondon['latitude'] < 0.0, 'XYZ pixel latitude is outside its expected tile.');

$distance = H60BRainIntelligence::distanceKm(-32.9870, 27.9325, -32.9870, 28.9325);
assertH60BRain($distance > 90.0 && $distance < 100.0, 'WGS84 distance calculation is outside expected tolerance.');
$bearing = H60BRainIntelligence::bearingDegrees(-32.9870, 27.9325, -32.9870, 28.9325);
assertH60BRain(abs($bearing - 90.0) < 0.1, 'Eastward bearing calculation is incorrect.');

$invalidPixelRejected = false;
try {
    H60BRainIntelligence::classifySourcePixel(256, 0, 0);
} catch (InvalidArgumentException) {
    $invalidPixelRejected = true;
}
assertH60BRain($invalidPixelRejected, 'Out-of-range pixel channels must be rejected.');

echo "H60B Rain Intelligence foundation tests passed.\n";
