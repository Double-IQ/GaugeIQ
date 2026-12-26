<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/ObservedFrameTimeline.php';

$times = static function (string $start, int $count, int $stepSeconds = 3600): array {
    $startEpoch = (new DateTimeImmutable($start, new DateTimeZone('UTC')))->getTimestamp();
    $result = [];
    for ($i = 0; $i < $count; $i++) {
        $result[] = gmdate('Y-m-d\\TH:i:s\\Z', $startEpoch + ($i * $stepSeconds));
    }
    return $result;
};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// Two exact matches anchor a four-frame hourly sequence. The remaining
// observations stay cloud-only and continue the same one-hour pattern.
$cloud = $times('2026-12-26T11:00:00Z', 4);
$rain = array_slice($cloud, 0, 2);
$selected = ObservedFrameTimeline::select($cloud, $rain);
$assert(count($selected) === 4, 'The rolling timeline must retain all four available cloud frames.');
$assert(array_column($selected, 'time') === array_reverse($cloud), 'The selected frames must be newest-first.');
$assert(array_column($selected, 'precipitationAvailable') === [false, false, true, true], 'Only the two exact cloud/rain matches may show precipitation.');

// The timeline may shift to any 15- or 30-minute anchor; it is not locked to
// quarter-hour or top-of-hour boundaries.
foreach (['2026-12-26T14:30:00Z', '2026-12-26T18:15:00Z'] as $shiftedStart) {
    $shiftedCloud = $times($shiftedStart, 4);
    $shifted = ObservedFrameTimeline::select($shiftedCloud, array_slice($shiftedCloud, 0, 2));
    $assert(count($shifted) === 4, 'A shifted hourly sequence must retain four cloud frames.');
    $assert($shifted[0]['time'] === $shiftedCloud[3], 'The rolling anchor must follow the available shifted timestamps.');
    $assert($shifted[2]['precipitationAvailable'] === true && $shifted[3]['precipitationAvailable'] === true, 'Shifted exact matches must remain paired.');
}

// No nearby-time substitution: a rain frame 15 minutes away is not a match.
$singleCloud = ['2026-12-26T11:00:00Z'];
$nearbyRain = ['2026-12-26T11:15:00Z'];
$single = ObservedFrameTimeline::select($singleCloud, $nearbyRain);
$assert(count($single) === 1 && $single[0]['precipitationAvailable'] === false, 'A 15-minute offset must remain cloud-only.');

// If only two hourly cloud observations exist, show both rather than failing
// the entire animation or inventing two additional frames.
$twoCloud = $times('2026-12-26T11:00:00Z', 2);
$two = ObservedFrameTimeline::select($twoCloud, $twoCloud);
$assert(count($two) === 2, 'A partial timeline must return the available real cloud frames.');
$assert(count(array_filter($two, static fn(array $frame): bool => $frame['precipitationAvailable'])) === 2, 'Both exact available matches must retain precipitation.');


$apiSource = file_get_contents(__DIR__ . '/../public/api/weather-map-frames.php');
$assert(is_string($apiSource), 'The weather-map frame API must be readable.');
$assert(str_contains($apiSource, "\$catalogueRequest = (string)"), 'The API must expose an explicit cloud-catalogue mode.');
$assert(substr_count($apiSource, "&& !\$catalogueRequest") === 2, 'Catalogue requests must bypass only the prepared-frame selection gates.');
$assert(str_contains($apiSource, "'sourceMode' => 'cloud-catalogue'"), 'The catalogue response must identify its source mode.');
$assert(str_contains($apiSource, "'cloudTimes' => \$catalogueTimes"), 'The catalogue response must expose eligible cloud timestamps.');
$assert(str_contains($apiSource, "'intervalTargetSeconds' => 3600"), 'The catalogue must advertise the one-hour target interval.');


$clientSource = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
$assert(is_string($clientSource), 'The weather-map client source must be readable.');
$assert(str_contains($clientSource, 'schedule.frames.length < 1 || schedule.frames.length > 4'), 'The client must accept one to four published frames.');
$assert(str_contains($clientSource, 'frames.length < 1 || frames.length > 4'), 'The current-frame refresh must accept partial animations.');
$assert(str_contains($apiSource, '$expectedCount < 1 || $expectedCount > 4'), 'The public API must accept a partial published set.');
$assert(str_contains($apiSource, '$expectedPublishedCount < 1 || $expectedPublishedCount > 4'), 'The prepared-marker validator must accept a partial published set.');

echo "Rolling exact-match cloud/rain timeline tests passed.\n";
