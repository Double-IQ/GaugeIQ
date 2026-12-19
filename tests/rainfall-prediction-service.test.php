<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/RainfallPredictionService.php';

function assertRainPrediction(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$now = strtotime('2026-12-19T12:00:00Z');
$observationTime = '2026-12-19T12:00:00Z';
$forecastTime = '2026-12-19T15:00:00Z';
$targetLat = -33.9000;
$targetLon = 18.4000;
$h60b = [[
    'time' => $observationTime,
    'rain_cells' => [[
        'latitude' => $targetLat,
        'longitude' => $targetLon,
        'distance_km' => 0.0,
        'intensity' => 'moderate',
        'rainfall_mm_per_hour' => 1.4,
        'quality_index_percent' => 95.0,
    ]],
]];
$motion = [
    'status' => 'movement_detected',
    'confidence' => 'high',
    'observations' => 4,
    'movement_bearing_degrees' => 90.0,
    'speed_kmh' => 5.0,
    'closing_speed_kmh' => 10.0,
    'arrival_minutes' => 40,
];

// Three hours at 5 km/h is a 15 km eastward translation.
$forecast = [[
    'time' => $forecastTime,
    'scan_type' => 'forecast',
    'rain_cells' => [[
        'latitude' => -33.9000,
        'longitude' => 18.5610,
        'distance_km' => 10.0,
        'bearing_degrees' => 90.0,
        'raw_precipitation_mm' => 0.7,
        'precipitation_mm_per_hour' => 0.7,
    ]],
]];
$ecmwf = [
    'source' => 'ECMWF IFS',
    'status' => 'rain_nearby',
    'updated_at' => '2026-12-19T11:55:00Z',
    'frames' => array_merge($forecast, [[
        'time' => '2026-12-19T18:00:00Z',
        'scan_type' => 'forecast',
        'rain_cells' => [[
            'latitude' => -33.9000,
            'longitude' => 18.7220,
            'distance_km' => 30.0,
            'bearing_degrees' => 90.0,
            'raw_precipitation_mm' => 0.9,
            'precipitation_mm_per_hour' => 0.9,
        ]],
    ]]),
    'current_frame' => ['time' => '2026-12-19T11:00:00Z', 'rain_cells' => []],
];
$originalEcmwfFrames = $ecmwf['frames'];
$built = RainfallPredictionService::build($ecmwf, $h60b, $motion, $targetLat, $targetLon, $now);

assertRainPrediction(count($built['ecmwf']['frames']) === 2, 'Both independent ECMWF three-hour forecast steps must be retained.');
assertRainPrediction(count($built['h60b_model']['frames']) === 2, 'The independent H60B model must produce +3h/+6h projections.');
assertRainPrediction(count($built['combined']['frames']) === 2, 'Both combined three-hour forecast steps must be generated.');
$projected = $built['h60b_model']['frames'][0]['rain_cells'][0] ?? null;
assertRainPrediction(is_array($projected), 'The projected H60B pixel is missing.');
assertRainPrediction(abs((float)$projected['latitude'] - $targetLat) < 0.01, 'Eastward projection unexpectedly changed latitude.');
assertRainPrediction((float)$projected['longitude'] > $targetLon, 'A 90-degree bearing must move the pixel east.');
assertRainPrediction(abs((float)$projected['distance_km'] - 15.0) < 1.0, 'The +3h H60B model projection did not travel approximately 15 km.');
$secondProjection = $built['h60b_model']['frames'][1]['rain_cells'][0] ?? null;
assertRainPrediction(is_array($secondProjection), 'The six-hour H60B projection is missing.');
assertRainPrediction(abs((float)$secondProjection['projection_lead_hours'] - 6.0) < 0.001, 'The second H60B model step must be +6h.');
assertRainPrediction(abs((float)$secondProjection['distance_km'] - 30.0) < 1.0, 'The +6h H60B model projection did not travel approximately 30 km.');
assertRainPrediction(strtotime($built['h60b_model']['frames'][1]['time']) - strtotime($built['h60b_model']['frames'][0]['time']) === 10800, 'H60B forecast steps must be three hours apart.');
$overlap = $built['combined']['frames'][0]['rain_cells'][0] ?? null;
assertRainPrediction(is_array($overlap), 'A same-time spatial overlap should appear in the combined output.');
assertRainPrediction(abs((float)$overlap['projection_lead_hours'] - 3.0) < 0.001, 'Combined projection must use the three-hour ECMWF frame valid time.');
assertRainPrediction(abs((float)$overlap['distance_km'] - 15.0) < 1.0, 'The same-time combined projection did not travel approximately 15 km.');
assertRainPrediction(abs((float)$overlap['h60b_rainfall_mm_per_hour'] - 1.4) < 0.001, 'H60B source rate was not preserved.');
assertRainPrediction(abs((float)$overlap['ecmwf_precipitation_mm_per_hour'] - 0.7) < 0.001, 'ECMWF source rate was not preserved.');
assertRainPrediction(!array_key_exists('combined_rainfall_mm_per_hour', $overlap), 'A synthetic blended rain rate must not be created.');
assertRainPrediction($built['combined']['status'] === 'agreement', 'Valid space/time overlap should set combined agreement status.');
assertRainPrediction($built['ecmwf']['current_frame'] === $ecmwf['current_frame'], 'The source ECMWF current frame was mutated.');
assertRainPrediction($ecmwf['frames'] === $originalEcmwfFrames, 'The original ECMWF source frames were mutated.');
assertRainPrediction(!array_key_exists('recorded_rain', $built['combined']), 'Recorded rainfall must not be a predictor input or vote.');

// Reliable-looking ECMWF data cannot create a GaugeIQ point without a reliable H60B track.
$lowMotion = $motion;
$lowMotion['confidence'] = 'low';
$withoutMotion = RainfallPredictionService::build($ecmwf, $h60b, $lowMotion, $targetLat, $targetLon, $now);
assertRainPrediction($withoutMotion['h60b_model']['frames'] === [], 'H60B projection must stop when motion confidence is low.');
assertRainPrediction($withoutMotion['combined']['status'] === 'insufficient_h60b_motion', 'Combined output must explain insufficient H60B motion.');
assertRainPrediction($withoutMotion['combined']['frames'] === [], 'No combined forecast points may be shown without reliable H60B motion.');

// A same-time ECMWF cell far from the projected H60B cell must not overlap.
$farEcmwf = $ecmwf;
$farEcmwf['frames'][0]['rain_cells'][0]['longitude'] = 19.0;
$noOverlap = RainfallPredictionService::build($farEcmwf, $h60b, $motion, $targetLat, $targetLon, $now);
assertRainPrediction($noOverlap['combined']['frames'][0]['rain_cells'] === [], 'Spatially separate forecasts must not be combined.');

// Past frames and frames beyond the six-hour model horizon are ignored.
$invalidTimes = $ecmwf;
$invalidTimes['frames'] = [
    ['time' => '2026-12-19T11:30:00Z', 'scan_type' => 'forecast', 'rain_cells' => $forecast[0]['rain_cells']],
    ['time' => '2026-12-19T11:40:00Z', 'scan_type' => 'forecast', 'rain_cells' => $forecast[0]['rain_cells']],
    ['time' => '2026-12-19T19:00:00Z', 'scan_type' => 'forecast', 'rain_cells' => $forecast[0]['rain_cells']],
];
$timeFiltered = RainfallPredictionService::build($invalidTimes, $h60b, $motion, $targetLat, $targetLon, $now);
assertRainPrediction(count($timeFiltered['h60b_model']['frames']) === 2, 'Independent H60B model should retain its +3h/+6h projections when ECMWF frames are unavailable.');
assertRainPrediction($timeFiltered['combined']['frames'] === [], 'Past and over-window frames must not enter the combined forecast.');

// The independent ECMWF view remains available even when the H60B observation is stale.
$staleH60b = $h60b;
$staleH60b[0]['time'] = '2026-12-19T09:00:00Z';
$stale = RainfallPredictionService::build($ecmwf, $staleH60b, $motion, $targetLat, $targetLon, $now);
assertRainPrediction(count($stale['ecmwf']['frames']) === 2, 'ECMWF independent forecast must survive stale H60B.');
assertRainPrediction($stale['h60b_model']['status'] === 'h60b_observation_stale', 'Stale H60B must be identified.');
assertRainPrediction($stale['combined']['status'] === 'h60b_observation_stale', 'Stale H60B must not produce a combined forecast.');

echo "Rainfall prediction separation and overlap tests passed.\n";
