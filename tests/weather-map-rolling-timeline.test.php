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

// The rolling anchor can shift to any available quarter-hour timestamp
// (for example :30 or :15); it is not locked to :00.
foreach (['2026-12-26T14:30:00Z', '2026-12-26T18:15:00Z'] as $shiftedStart) {
    $shiftedCloud = $times($shiftedStart, 4);
    $shifted = ObservedFrameTimeline::select($shiftedCloud, array_slice($shiftedCloud, 0, 2));
    $assert(count($shifted) === 4, 'A shifted hourly sequence must retain four cloud frames.');
    $assert($shifted[0]['time'] === $shiftedCloud[3], 'The rolling anchor must follow the available shifted timestamps.');
    $assert($shifted[2]['precipitationAvailable'] === true && $shifted[3]['precipitationAvailable'] === true, 'Shifted exact matches must remain paired.');
}

// A newer cloud sequence wins even when an older sequence has more rain
// matches. The newer sequence keeps moving and uses cloud-only frames where
// its exact H60B counterparts are not yet available.
$olderCloud = $times('2026-12-26T11:00:00Z', 4);
$newerCloud = $times('2026-12-26T14:30:00Z', 4);
$rollingCloud = array_merge($olderCloud, $newerCloud);
$rollingRain = array_merge($olderCloud, array_slice($newerCloud, 0, 2));
$rolling = ObservedFrameTimeline::select($rollingCloud, $rollingRain);
$assert(array_column($rolling, 'time') === array_reverse($newerCloud), 'The newest full cloud sequence must win over an older sequence with more rain matches.');
$assert(array_column($rolling, 'precipitationAvailable') === [false, false, true, true], 'The newest sequence must keep its exact rain pairs and fill later slots with cloud-only frames.');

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
$assert(str_contains($apiSource, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($apiSource, 'hash_equals'), 'The home-server cloud catalogue must require shared-token authentication.');
$assert(str_contains($apiSource, "'cloudTimes' => \$catalogueTimes"), 'The catalogue response must expose eligible cloud timestamps.');
$assert(str_contains($apiSource, "'regions' => \$catalogueRegions"), 'The catalogue must expose all configured GaugeIQ regions for clipping.');
$assert(str_contains($apiSource, "'intervalTargetSeconds' => 3600"), 'The catalogue must advertise the one-hour target interval.');
$assert(str_contains($apiSource, "'frameLimit' => 4"), 'The catalogue must advertise the four-frame rolling limit.');


$clientSource = file_get_contents(__DIR__ . '/../public/js/weather-map.js');
$assert(is_string($clientSource), 'The weather-map client source must be readable.');
$assert(str_contains($clientSource, 'The rolling observed satellite timeline targets one-hour') && str_contains($clientSource, ': 1;'), 'A single available satellite frame must retain the one-hour target interval.');
$assert(str_contains($clientSource, 'schedule.frames.length < 1 || schedule.frames.length > 4'), 'The client must accept one to four published frames.');
$assert(str_contains($clientSource, 'frames.length < 1 || frames.length > 4'), 'The current-frame refresh must accept partial animations.');
$assert(str_contains($apiSource, '$expectedCount < 1 || $expectedCount > 4'), 'The public API must accept a partial published set.');
$assert(str_contains($apiSource, '$expectedPublishedCount < 1 || $expectedPublishedCount > 4'), 'The prepared-marker validator must accept a partial published set.');


$ingestSource = file_get_contents(__DIR__ . '/../public/api/rain-server-ingest.php');
$assert(is_string($ingestSource), 'The rain-server ingest endpoint must be readable.');
$assert(str_contains($ingestSource, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($ingestSource, 'hash_equals'), 'Native rain uploads must require constant-time shared-token authentication.');
$assert(str_contains($ingestSource, 'H60BNativeGridArchive::validateArchive($temporaryPath, $time)'), 'Uploaded native archives must be validated before publication.');
$assert(str_contains($ingestSource, 'rename($temporaryPath, $targetPath)'), 'Validated native archives must publish atomically.');

$timelineSource = file_get_contents(__DIR__ . '/../public/api/rain-server-timeline.php');
$assert(is_string($timelineSource), 'The rain-server timeline endpoint must be readable.');
$assert(str_contains($timelineSource, 'HTTP_X_GAUGEIQ_RAIN_TOKEN') && str_contains($timelineSource, 'hash_equals'), 'Timeline publication must require shared-token authentication.');
$assert(str_contains($timelineSource, '!== 3600'), 'Timeline publication must enforce one-hour spacing.');
$assert(str_contains($timelineSource, 'clipBounds') && str_contains($timelineSource, 'RainServerLogger::log'), 'The manifest must retain clipping bounds and write visible diagnostics.');
$assert(str_contains($timelineSource, 'H60BNativeGridArchive::validateArchive($archivePath, $time)'), 'Only exact validated H60B archives may be marked as precipitation frames.');
$assert(str_contains($timelineSource, 'rain-server-timeline.json'), 'The rolling timeline must be atomically persisted for the prefetch worker.');

$homeSyncSource = file_get_contents(__DIR__ . '/../tools/h60b-home-server/sync-h60b-to-cpanel.sh');
$assert(is_string($homeSyncSource), 'The home-server synchronization script must be readable.');
$assert(str_contains($homeSyncSource, '--ftp-pasv --netrc-file'), 'H-SAF retrieval must use passive FTP and a private netrc file.');
$assert(str_contains($homeSyncSource, 'GAUGEIQ_RAIN_STATUS_URL') && str_contains($homeSyncSource, 'report_sync_exit'), 'Home-sync failures must be reported to the app-visible rain-server log.');
$assert(str_contains($homeSyncSource, 'required=$((anchor - slot * 3600))'), 'The home server must select exact one-hour cloud slots.');
$assert(!str_contains($homeSyncSource, 'best_pairs') && str_contains($homeSyncSource, 'must not pin the cloud layer to an older sequence'), 'The home server must keep the newest cloud sequence rolling independently of older rain-match density.');
$assert(str_contains($homeSyncSource, 'product="${RAIN_FILE_BY_EPOCH[$epoch]:-}"') && str_contains($homeSyncSource, 'observation_time="${CLOUD_BY_EPOCH[$epoch]}"'), 'Only H60B files keyed by the exact selected cloud timestamp may be downloaded.');
$assert(str_contains($homeSyncSource, 'REGION_MIN_LON') && str_contains($homeSyncSource, '"$REGION_MIN_LON" "$REGION_MIN_LAT" "$REGION_MAX_LON" "$REGION_MAX_LAT"'), 'The home server must pass the union of configured map regions to the native decoder.');
$assert(str_contains($homeSyncSource, 'BOUNDS_CHANGED=true') && str_contains($homeSyncSource, 'LOCAL_SOURCE_BY_EPOCH') && str_contains($homeSyncSource, 'LOCAL_ARCHIVE_BY_EPOCH'), 'The home server must reuse retained sources and re-decode when configured map bounds change.');
$assert(str_contains($homeSyncSource, 'keep_sources') && str_contains($homeSyncSource, 'region-bounds.json'), 'Only selected source frames and the last successfully published region bounds may be retained.');
$assert(str_contains($homeSyncSource, 'H60B source: $product'), 'The home server must download only the selected matching source files.');
$assert(!str_contains($homeSyncSource, 'github.com'), 'The home-server rain path must not depend on GitHub at runtime.');
$assert(!str_contains($homeSyncSource, 'python'), 'The production home-server path must use the native decoder, not Python.');
$assert(str_contains($homeSyncSource, 'acquisition_failed=true'), 'A failed selected H60B transfer must preserve the previous published timeline.');
$assert(str_contains($homeSyncSource, 'if (( paired_count > 0 )); then'), 'Local rain archives may be pruned only after a successful publication containing exact rain matches.');

echo "Rolling exact-match cloud/rain timeline tests passed.\n";
