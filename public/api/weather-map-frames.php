<?php
declare(strict_types=1);

$configPath = __DIR__ . '/../../config/local.php';
if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

try {
    if (!is_file($configPath)) throw new RuntimeException('GaugeIQ is not installed.');
    $config = require $configPath;
    require_once __DIR__ . '/../../app/Database.php';
    require_once __DIR__ . '/../../app/WeatherMapRegionSettings.php';
    require_once __DIR__ . '/../../app/ObservedRainfallMatcher.php';
    $pdo = (new Database($config))->pdo();
    // filter_input() reads the SAPI request data and does not reliably see
    // manually populated $_GET values when this API is included by the CLI
    // prefetch job. Fall back to the request array while keeping validation.
    $locationId = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT);
    if ($locationId === null) {
        $locationId = filter_var($_GET['location_id'] ?? null, FILTER_VALIDATE_INT);
    }
    if ($locationId === false || $locationId === null || !in_array($locationId, [1, 2], true)) $locationId = 1;
    $regionBounds = WeatherMapRegionSettings::get($pdo, $locationId, $config);

    // Cache the source catalogue for one hour: GaugeIQ, not the phone, decides
    // which synchronised observation timestamps are used for the animation.
    $cacheRoot = (string)($config['weather_map_cache']['directory'] ?? (dirname(__DIR__, 2) . '/storage/weather-map-cache'));
    if ($cacheRoot === '' || $cacheRoot[0] !== '/') throw new RuntimeException('Invalid weather-map cache directory.');
    $directory = rtrim($cacheRoot, '/') . '/eumetsat';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('EUMETSAT cache directory is unavailable.');

    // Public browsers consume only the atomically published, fully prepared
    // frame set. They must not depend on a live WMS catalogue request: the
    // prefetch worker owns catalogue discovery and only publishes after every
    // PNG tile has been downloaded, processed and verified.
    $catalogueRequest = (string)($_GET['catalogue'] ?? '') === '1';
    if ($catalogueRequest) {
        $tokenValue = $config['rain_server_ingest_token'] ?? getenv('GAUGEIQ_RAIN_SERVER_TOKEN');
        $expectedToken = is_string($tokenValue) ? trim($tokenValue) : '';
        $providedToken = trim((string)($_SERVER['HTTP_X_GAUGEIQ_RAIN_TOKEN'] ?? ''));
        if ($expectedToken === '' || $providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Rain-server authentication failed.'], JSON_UNESCAPED_SLASHES);
            exit;
        }
    }

    if (!defined('GAUGEIQ_EUMETSAT_PREFETCH') && !$catalogueRequest) {
        $preparedDirectory = $directory . '/prepared';
        $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
        $publishedSetPath = $preparedDirectory . '/published-set-' . $regionHash . '.json';
        $publishedSetContents = is_file($publishedSetPath) ? file_get_contents($publishedSetPath) : false;
        $publishedSet = is_string($publishedSetContents) ? json_decode($publishedSetContents, true) : null;
        $publishedFrames = is_array($publishedSet['frames'] ?? null) ? $publishedSet['frames'] : [];
        $publishedCadence = (string)($publishedSet['cadence'] ?? '');
        $expectedCount = in_array($publishedCadence, ['approximately-30-minute', 'approximately-hourly', 'approximately-hourly-fallback'], true)
            ? min(4, max(1, (int)($publishedSet['expectedFrameCount'] ?? count($publishedFrames))))
            : 0;
        // Cloud-frame publication is authoritative. H60B provenance is optional
        // metadata: a missing or inconsistent rainfall marker must suppress only
        // precipitation, never make the prepared cloud animation disappear.
        $nativeNetcdfSet = is_array($publishedSet) &&
            ($publishedSet['rainfallSource'] ?? '') === 'H60B native NetCDF' &&
            (float)($publishedSet['rainfallThresholdMmPerHour'] ?? 0.0) === 0.2;
        if (!is_array($publishedSet) ||
            ($publishedSet['bounds'] ?? null) !== $regionBounds ||
            (int)($publishedSet['minZoom'] ?? 0) !== 2 ||
            (int)($publishedSet['maxZoom'] ?? 0) !== 2 ||
            $expectedCount < 1 || $expectedCount > 4 ||
            count($publishedFrames) !== $expectedCount) {
            throw new RuntimeException('No complete prepared EUMETSAT observation set is currently published.');
        }

        $frames = [];
        $timestamps = [];
        foreach ($publishedFrames as $slot => $publishedFrame) {
            if (!is_array($publishedFrame)) throw new RuntimeException('The published EUMETSAT frame set is invalid.');
            $time = (string)($publishedFrame['time'] ?? '');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $time, new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
                throw new RuntimeException('The published EUMETSAT frame timestamp is invalid.');
            }
            $markerPath = $preparedDirectory . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
            $markerContents = is_file($markerPath) ? file_get_contents($markerPath) : false;
            $marker = is_string($markerContents) ? json_decode($markerContents, true) : null;
            if (!is_array($marker) ||
                ($marker['time'] ?? null) !== $time ||
                ($marker['bounds'] ?? null) !== $regionBounds ||
                (int)($marker['minZoom'] ?? 0) !== 2 ||
                (int)($marker['maxZoom'] ?? 0) !== 2 ||
                trim((string)($marker['preparedAt'] ?? '')) === '' ||
                (string)($publishedFrame['preparedAt'] ?? '') !== (string)$marker['preparedAt']) {
                throw new RuntimeException('A published EUMETSAT cloud frame is incomplete or its marker is invalid.');
            }

            // Validate H60B separately. Any provenance mismatch is treated as
            // rainfall unavailable; the already verified cloud frame stays live.
            $precipitationAvailable = false;
            $precipitationSource = null;
            $rainObservationTime = '';
            $rainAgeMinutes = 0;
            if ($nativeNetcdfSet && (bool)($marker['precipitationAvailable'] ?? false)) {
                $candidateRainTime = (string)($marker['precipitationObservationTime'] ?? '');
                $candidateRainDate = $candidateRainTime !== ''
                    ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $candidateRainTime, new DateTimeZone('UTC'))
                    : false;
                $candidateRainAge = $candidateRainDate instanceof DateTimeImmutable
                    ? (int)floor(abs($date->getTimestamp() - $candidateRainDate->getTimestamp()) / 60)
                    : -1;
                $markerGridHash = (string)($marker['nativeGridSha256'] ?? '');
                $frameGridHash = (string)($publishedFrame['nativeGridSha256'] ?? '');
                $rainfallValid =
                    ($marker['rainfallSource'] ?? '') === 'H60B native NetCDF' &&
                    ($publishedFrame['rainfallSource'] ?? '') === 'H60B native NetCDF' &&
                    (float)($marker['rainfallThresholdMmPerHour'] ?? 0.0) === 0.2 &&
                    (float)($publishedFrame['rainfallThresholdMmPerHour'] ?? 0.0) === 0.2 &&
                    ($marker['precipitationSource'] ?? null) === 'H60B native NetCDF' &&
                    ($publishedFrame['precipitationSource'] ?? null) === 'H60B native NetCDF' &&
                    $candidateRainDate instanceof DateTimeImmutable &&
                    $candidateRainDate->format('Y-m-d\\TH:i:s\\Z') === $candidateRainTime &&
                    $candidateRainAge === 0 && $candidateRainTime === $time &&
                    (int)($marker['precipitationAgeMinutes'] ?? -1) === $candidateRainAge &&
                    ($publishedFrame['precipitationObservationTime'] ?? null) === $candidateRainTime &&
                    (int)($publishedFrame['precipitationAgeMinutes'] ?? -1) === $candidateRainAge &&
                    preg_match('/^[a-f0-9]{64}$/', $markerGridHash) === 1 &&
                    $frameGridHash === $markerGridHash &&
                    (bool)($publishedFrame['precipitationAvailable'] ?? false);
                if ($rainfallValid) {
                    $precipitationAvailable = true;
                    $precipitationSource = 'H60B native NetCDF';
                    $rainObservationTime = $candidateRainTime;
                    $rainAgeMinutes = $candidateRainAge;
                }
            }

            $timestamps[] = $date->getTimestamp();
            $frames[] = [
                'slot' => (int)$slot,
                'type' => 'past',
                'time' => $time,
                'source' => 'EUMETSAT MSG satellite observation',
                'serverProxy' => true,
                'regionBounds' => $regionBounds,
                'preparedAt' => (string)$marker['preparedAt'],
                'cloudStyleVersion' => (int)($marker['cloudStyleVersion'] ?? 0),
                'precipitationSource' => $precipitationSource,
                'precipitationAvailable' => $precipitationAvailable,
                'precipitationThresholdMmPerHour' => 0.2,
                'precipitationObservationTime' => $precipitationAvailable ? $rainObservationTime : null,
                'precipitationAgeMinutes' => $precipitationAvailable ? $rainAgeMinutes : null,
            ];
        }

        $latestTimestamp = max($timestamps);
        $latestTime = gmdate('Y-m-d\\TH:i:s\\Z', $latestTimestamp);

        // Feed freshness comes from the scheduled catalogue check, not the
        // prepared animation's shared frame time. Read its atomic diagnostic
        // snapshot so cloud and H60B retain independent timestamps without
        // making an upstream WMS request from this public endpoint.
        $statusPath = dirname(__DIR__, 2) . '/storage/eumetsat-prefetch-status.json';
        $statusContents = is_file($statusPath) ? file_get_contents($statusPath) : false;
        $prefetchStatus = is_string($statusContents) ? json_decode($statusContents, true) : null;
        $locationDiagnostics = is_array($prefetchStatus['diagnostics'][(string)$locationId] ?? null)
            ? $prefetchStatus['diagnostics'][(string)$locationId]
            : [];
        $latestByLayer = is_array($locationDiagnostics['latestByLayer'] ?? null)
            ? $locationDiagnostics['latestByLayer']
            : [];
        $catalogueCheckedAt = (string)($locationDiagnostics['catalogueCheckedAt'] ?? '');

        echo json_encode([
            'source' => 'EUMETSAT',
            'sourceMode' => 'prepared-cache',
            'cadence' => $publishedCadence,
            'cadenceIntervalMinutes' => $publishedCadence === 'approximately-30-minute' ? 30 : 60,
            'frames' => $frames,
            'refreshedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
            'diagnostics' => [
                'latestByLayer' => $latestByLayer,
                'latestCommon' => $locationDiagnostics['latestCommon'] ?? $latestTime,
                'latestCommonAgeMinutes' => $locationDiagnostics['latestCommonAgeMinutes'] ?? max(0, (int)floor((time() - $latestTimestamp) / 60)),
                'catalogueCheckedAt' => $catalogueCheckedAt !== '' ? $catalogueCheckedAt : null,
                'latestLayerAgeMinutes' => $locationDiagnostics['latestLayerAgeMinutes'] ?? [],
            ],
            'serverProxy' => true,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    $capabilitiesPath = $directory . '/wms-capabilities.xml';
    $capabilitiesLock = fopen($capabilitiesPath . '.lock', 'c');
    if ($capabilitiesLock === false || !flock($capabilitiesLock, LOCK_EX)) throw new RuntimeException('Could not lock the EUMETSAT catalogue cache.');
    try {
        // Every server-side prefetch must check the live catalogue, even within the same hour.
        // Public requests retain the hourly cache to avoid repeated upstream catalogue downloads.
        if (defined('GAUGEIQ_EUMETSAT_PREFETCH') || !is_file($capabilitiesPath) || gmdate('YmdH', (int)filemtime($capabilitiesPath)) !== gmdate('YmdH')) {
            $ch = curl_init('https://view.eumetsat.int/geoserver/ows?service=WMS&version=1.3.0&request=GetCapabilities');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
                CURLOPT_HTTPHEADER => ['Accept: application/xml,text/xml'],
                CURLOPT_USERAGENT => 'GaugeIQ-WeatherMap/1.0',
            ]);
            $xml = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!is_string($xml) || $status !== 200 || stripos($xml, '<WMS_Capabilities') === false) {
                throw new RuntimeException('The live EUMETSAT WMS catalogue could not be refreshed.');
            }
            $tmp = $capabilitiesPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
            if (file_put_contents($tmp, $xml, LOCK_EX) !== strlen($xml) || !rename($tmp, $capabilitiesPath)) {
                @unlink($tmp);
                throw new RuntimeException('Could not save the EUMETSAT WMS catalogue.');
            }
        }
        $xml = (string)file_get_contents($capabilitiesPath);
    } finally {
        flock($capabilitiesLock, LOCK_UN);
        fclose($capabilitiesLock);
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) throw new RuntimeException('The EUMETSAT WMS catalogue is invalid.');
    $xpath = new DOMXPath($document);
    // Expand the catalogue's actual time dimensions. Never manufacture an
    // observation timestamp by rounding the catalogue's latest time to :00.
    $layerTimes = [];
    $layerLatestTimestamps = [];
    // EUMETSAT catalogue ranges can include timestamps later than the current
    // time. Diagnostics must report completed observations only, in UTC ISO
    // timestamps; the admin interface converts these to Johannesburg time.
    $nowTimestamp = time();
    $catalogueForceRefreshed = false;
    foreach (['msg_fes:clm', 'msg_fes:rgb_naturalenhncd'] as $layerName) {
        $nameNodes = $xpath->query('//*[local-name()="Layer"]/*[local-name()="Name" and normalize-space(text())="' . $layerName . '"]');
        // EUMETView can briefly serve a partial/stale capabilities document.
        // If a required layer is absent, bypass the hourly local cache once
        // before declaring the upstream layer unavailable.
        if ((!$nameNodes || $nameNodes->length !== 1) && !$catalogueForceRefreshed) {
            $catalogueForceRefreshed = true;
            $ch = curl_init('https://view.eumetsat.int/geoserver/ows?service=WMS&version=1.3.0&request=GetCapabilities');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
                CURLOPT_HTTPHEADER => ['Accept: application/xml,text/xml'],
                CURLOPT_USERAGENT => 'GaugeIQ-WeatherMap/1.0',
            ]);
            $freshXml = curl_exec($ch);
            $freshStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($freshXml) && $freshStatus === 200 && stripos($freshXml, '<WMS_Capabilities') !== false) {
                $freshDocument = new DOMDocument();
                $previous = libxml_use_internal_errors(true);
                $freshLoaded = $freshDocument->loadXML($freshXml, LIBXML_NONET | LIBXML_NOBLANKS);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if ($freshLoaded) {
                    $freshTmp = $capabilitiesPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
                    if (file_put_contents($freshTmp, $freshXml, LOCK_EX) === strlen($freshXml) && rename($freshTmp, $capabilitiesPath)) {
                        $document = $freshDocument;
                        $xpath = new DOMXPath($document);
                        $xml = $freshXml;
                        $nameNodes = $xpath->query('//*[local-name()="Layer"]/*[local-name()="Name" and normalize-space(text())="' . $layerName . '"]');
                    } else {
                        @unlink($freshTmp);
                    }
                }
            }
        }
        if (!$nameNodes || $nameNodes->length !== 1) throw new RuntimeException('Required EUMETSAT layer is missing after a fresh catalogue check: ' . $layerName);
        $layer = $nameNodes->item(0)->parentNode;
        $timeNode = null;
        for ($node = $layer; $node instanceof DOMElement && $timeNode === null; $node = $node->parentNode) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement &&
                    in_array($child->localName, ['Dimension', 'Extent'], true) &&
                    strtolower((string)$child->getAttribute('name')) === 'time') {
                    $timeNode = $child;
                    break;
                }
            }
        }
        if (!$timeNode) throw new RuntimeException('EUMETSAT time dimension is missing: ' . $layerName);
        $dimension = trim((string)$timeNode->textContent);
        $available = [];
        foreach (preg_split('/\s*,\s*/', $dimension, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)\/(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)\/PT(10|15)M$/', $entry, $parts)) {
                $rangeStart = new DateTimeImmutable($parts[1], new DateTimeZone('UTC'));
                $last = new DateTimeImmutable($parts[2], new DateTimeZone('UTC'));
                $stepSeconds = (int)$parts[3] * 60;

                // WMS time dimensions can span several years. Expanding the
                // entire history with a small fixed iteration cap silently
                // stopped at old dates, leaving no observations near "now".
                // GaugeIQ only needs a recent window to select the two one-hour
                // animation endpoints, so expand the latest 48 hours of each range.
                $windowStart = $last->modify('-48 hours');
                $cursor = $rangeStart > $windowStart ? $rangeStart : $windowStart;
                for (; $cursor <= $last; $cursor = $cursor->modify('+' . $stepSeconds . ' seconds')) {
                    $available[$cursor->getTimestamp()] = true;
                }
                continue;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/', $entry)) {
                $parsed = new DateTimeImmutable($entry, new DateTimeZone('UTC'));
                $available[$parsed->getTimestamp()] = true;
                continue;
            }
            throw new RuntimeException('Unsupported EUMETSAT time dimension format for ' . $layerName . '.');
        }
        if ($available === []) throw new RuntimeException('EUMETSAT has no usable observation timestamps for ' . $layerName . '.');
        $completedLayerTimes = array_values(array_filter(
            array_map('intval', array_keys($available)),
            static fn(int $timestamp): bool => $timestamp <= $nowTimestamp
        ));
        if ($completedLayerTimes === []) {
            throw new RuntimeException('EUMETSAT has no completed observation available for ' . $layerName . '.');
        }
        $layerLatestTimestamps[$layerName] = gmdate('Y-m-d\\TH:i:s\\Z', max($completedLayerTimes));
        $layerTimes[] = $available;
    }

    $rainObservationTimestamps = [];
    // Rainfall is an independent optional WMS image-tile feed. Record its
    // newest completed observation for health reporting, but never let a
    // missing/late rainfall layer block the cloud animation schedule.
    try {
        $rainLayerName = 'msg_fes:h60b';
        $rainNameNodes = $xpath->query('//*[local-name()="Layer"]/*[local-name()="Name" and normalize-space(text())="' . $rainLayerName . '"]');
        if ($rainNameNodes && $rainNameNodes->length === 1) {
            $rainLayer = $rainNameNodes->item(0)->parentNode;
            $rainTimeNode = null;
            for ($node = $rainLayer; $node instanceof DOMElement && $rainTimeNode === null; $node = $node->parentNode) {
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement &&
                        in_array($child->localName, ['Dimension', 'Extent'], true) &&
                        strtolower((string)$child->getAttribute('name')) === 'time') {
                        $rainTimeNode = $child;
                        break;
                    }
                }
            }
            if ($rainTimeNode instanceof DOMElement) {
                foreach (preg_split('/\\s*,\\s*/', trim((string)$rainTimeNode->textContent), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
                    if (preg_match('/^(\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?Z)\\/(\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?Z)\\/PT(10|15)M$/', $entry, $parts)) {
                        $rangeStart = (new DateTimeImmutable($parts[1], new DateTimeZone('UTC')))->getTimestamp();
                        $rangeEnd = (new DateTimeImmutable($parts[2], new DateTimeZone('UTC')))->getTimestamp();
                        $stepSeconds = (int)$parts[3] * 60;
                        $completedEnd = min($rangeEnd, $nowTimestamp);
                        if ($completedEnd >= $rangeStart) {
                            $windowStart = max($rangeStart, $completedEnd - 48 * 3600);
                            $firstStep = (int)ceil(($windowStart - $rangeStart) / $stepSeconds);
                            for ($epoch = $rangeStart + ($firstStep * $stepSeconds); $epoch <= $completedEnd; $epoch += $stepSeconds) {
                                $rainObservationTimestamps[$epoch] = true;
                            }
                        }
                    } elseif (preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d+)?Z$/', $entry)) {
                        $epoch = (new DateTimeImmutable($entry, new DateTimeZone('UTC')))->getTimestamp();
                        if ($epoch <= $nowTimestamp) $rainObservationTimestamps[$epoch] = true;
                    }
                }
                if ($rainObservationTimestamps !== []) {
                    $layerLatestTimestamps[$rainLayerName] = gmdate('Y-m-d\\TH:i:s\\Z', max(array_map('intval', array_keys($rainObservationTimestamps))));
                }
            }
        }
    } catch (Throwable $rainCatalogueError) {
        // Rainfall health is reported as unavailable when its optional catalogue
        // entry cannot be read; cloud scheduling remains independent.
        error_log('GaugeIQ optional rainfall catalogue check failed: ' . $rainCatalogueError->getMessage());
    }

    // Satellite imagery freshness is governed by the cloud mask and Natural Colour RGB.
    // H60B rainfall is an optional overlay with its own slower publication cadence;
    // it must never hold the entire observed satellite animation several hours back.
    $commonTimes = array_intersect_key($layerTimes[0], $layerTimes[1]);
    if ($commonTimes === []) throw new RuntimeException('EUMETSAT cloud-mask and Natural Colour RGB observations have no common timestamps.');
    $availableTimes = array_map('intval', array_keys($commonTimes));
    sort($availableTimes, SORT_NUMERIC);

    // Rainfall WMS imagery is optional and has its own observation timestamps.
    // It is reported for feed health and matched to cloud frames separately;
    // it never controls cloud frame selection or cloud animation freshness.

    // Diagnostics report the newest common catalogue observation, but public
    // clients must only be given frames that are already fully prepared.
    // Public clients only receive complete, prepared observed frames.
    $eligibleTimes = array_values(array_filter(
        $availableTimes,
        static fn(int $timestamp): bool => $timestamp <= $nowTimestamp
    ));
    if ($eligibleTimes === []) {
        throw new RuntimeException('EUMETSAT has no completed common observation available for cloud-mask and Natural Colour RGB layers.');
    }
    $latestObservation = max($eligibleTimes);
    $commonLatestTimestamp = gmdate('Y-m-d\\TH:i:s\\Z', $latestObservation);

    // The home rain server needs the full eligible cloud catalogue so it can
    // compare exact H60B timestamps before downloading any NetCDF files. This
    // read-only mode exposes genuine cloud-mask/Natural Colour intersections;
    // it does not expose unprepared tile URLs or alter the browser animation.
    if ($catalogueRequest && !defined('GAUGEIQ_EUMETSAT_PREFETCH')) {
        $catalogueTimes = array_map(
            static fn(int $timestamp): string => gmdate('Y-m-d\\TH:i:s\\Z', $timestamp),
            $eligibleTimes
        );
        // Location 1 is the active map region. Include location 2 only when
        // it has explicit coordinates; an unconfigured location resolves to a
        // broad default footprint and must not inflate the home-server clip.
        $catalogueRegions = [];
        $primaryRegionBounds = WeatherMapRegionSettings::get($pdo, 1, $config);
        $catalogueRegions[] = [
            'locationId' => 1,
            'bounds' => array_map('floatval', array_values($primaryRegionBounds)),
        ];
        $secondLocationStatement = $pdo->prepare(
            "SELECT `key`, `value` FROM gaugeiq_settings WHERE `key` IN (?, ?)"
        );
        $secondLocationStatement->execute(['second_location_latitude', 'second_location_longitude']);
        $secondLocationSettings = [];
        foreach ($secondLocationStatement->fetchAll(PDO::FETCH_ASSOC) as $setting) {
            $secondLocationSettings[(string)$setting['key']] = $setting['value'];
        }
        if (is_numeric($secondLocationSettings['second_location_latitude'] ?? null) &&
            is_numeric($secondLocationSettings['second_location_longitude'] ?? null)) {
            $secondRegionBounds = WeatherMapRegionSettings::get($pdo, 2, $config);
            $catalogueRegions[] = [
                'locationId' => 2,
                'bounds' => array_map('floatval', array_values($secondRegionBounds)),
            ];
        }
        echo json_encode([
            'source' => 'EUMETSAT',
            'sourceMode' => 'cloud-catalogue',
            'intervalTargetSeconds' => 3600,
            'frameLimit' => 4,
            'cloudTimes' => $catalogueTimes,
            'regions' => $catalogueRegions,
            'latestCloudTime' => $catalogueTimes !== [] ? $catalogueTimes[count($catalogueTimes) - 1] : null,
            'catalogueCheckedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    // The scheduled prefetch job selects source observations before their
    // tiles exist. Public clients consume only the last atomically published
    // complete set, so a partially prepared replacement never leaks to phones.
    $preparedFrameMarkers = [];
    if (!defined('GAUGEIQ_EUMETSAT_PREFETCH') && !$catalogueRequest) {
        $preparedDirectory = $directory . '/prepared';
        $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
        $publishedSetPath = $preparedDirectory . '/published-set-' . $regionHash . '.json';
        $publishedSetContents = is_file($publishedSetPath) ? file_get_contents($publishedSetPath) : false;
        $publishedSet = is_string($publishedSetContents) ? json_decode($publishedSetContents, true) : null;
        $publishedFrames = is_array($publishedSet['frames'] ?? null) ? $publishedSet['frames'] : [];
        $publishedCadence = (string)($publishedSet['cadence'] ?? '');
        $expectedPublishedCount = in_array($publishedCadence, ['approximately-30-minute', 'approximately-hourly', 'approximately-hourly-fallback'], true)
            ? min(4, max(1, (int)($publishedSet['expectedFrameCount'] ?? count($publishedFrames))))
            : 0;
        if (!is_array($publishedSet) ||
            ($publishedSet['bounds'] ?? null) !== $regionBounds ||
            (int)($publishedSet['minZoom'] ?? 0) !== 2 ||
            (int)($publishedSet['maxZoom'] ?? 0) !== 2 ||
            $expectedPublishedCount < 1 || $expectedPublishedCount > 4 ||
            count($publishedFrames) !== $expectedPublishedCount) {
            throw new RuntimeException('No complete prepared EUMETSAT observation set is currently published.');
        }
        $preparedTimes = [];
        foreach ($publishedFrames as $publishedFrame) {
            if (!is_array($publishedFrame)) continue;
            $candidateTime = (string)($publishedFrame['time'] ?? '');
            $candidateDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $candidateTime, new DateTimeZone('UTC'));
            if (!$candidateDate || $candidateDate->format('Y-m-d\\TH:i:s\\Z') !== $candidateTime) continue;
            $candidateTimestamp = $candidateDate->getTimestamp();
            if (!in_array($candidateTimestamp, $eligibleTimes, true)) continue;
            $markerPath = $preparedDirectory . '/' .
                hash('sha256', $candidateTime . '|' . $regionHash) . '.json';
            if (!is_file($markerPath)) continue;
            $markerContents = file_get_contents($markerPath);
            $markerData = is_string($markerContents) ? json_decode($markerContents, true) : null;
            if (!is_array($markerData) ||
                ($markerData['time'] ?? null) !== $candidateTime ||
                ($markerData['bounds'] ?? null) !== $regionBounds ||
                (int)($markerData['minZoom'] ?? 0) !== 2 ||
                (int)($markerData['maxZoom'] ?? 0) !== 2 ||
                trim((string)($markerData['preparedAt'] ?? '')) === '' ||
                (string)($publishedFrame['preparedAt'] ?? '') !== (string)$markerData['preparedAt']) {
                continue;
            }
            $preparedFrameMarkers[$candidateTimestamp] = $markerData;
            $preparedTimes[] = $candidateTimestamp;
        }
        if (count($preparedTimes) !== $expectedPublishedCount) {
            throw new RuntimeException('The published EUMETSAT frame set is incomplete or its prepared tiles are missing.');
        }
        $eligibleTimes = $preparedTimes;
    }

    // Cloud-mask and Natural Colour RGB alone determine the animation.
    // Prefer four genuine observations exactly 60 minutes apart. Only when no
    // complete hourly sequence exists, fall back to four observations 30
    // minutes apart. Rainfall is matched independently and cannot move the
    // cloud animation backwards.
    $eligibleTimes = array_values(array_unique(array_map('intval', $eligibleTimes)));
    rsort($eligibleTimes, SORT_NUMERIC);
    if ($eligibleTimes === []) {
        throw new RuntimeException('EUMETSAT has no completed common cloud observations available.');
    }

    $cloudTimestampSet = array_fill_keys($eligibleTimes, true);
    $findCadenceSequence = static function (array $timestampSet, int $cadenceSeconds): ?array {
        $timestamps = array_map('intval', array_keys($timestampSet));
        rsort($timestamps, SORT_NUMERIC);
        foreach ($timestamps as $anchorTimestamp) {
            $candidateFrames = [];
            $complete = true;
            for ($slot = 0; $slot < 4; $slot++) {
                $requiredTimestamp = $anchorTimestamp - ($slot * $cadenceSeconds);
                if (!isset($timestampSet[$requiredTimestamp])) {
                    $complete = false;
                    break;
                }
                $candidateFrames[] = $requiredTimestamp;
            }
            if ($complete) return $candidateFrames;
        }
        return null;
    };

    $selectedCadenceSeconds = 3600;
    $selectedCadenceLabel = 'approximately-hourly';
    $requestedTimeline = trim((string)($_GET['selected_times'] ?? ''));
    if ($requestedTimeline !== '') {
        $requestedTimes = explode(',', $requestedTimeline);
        if (count($requestedTimes) < 1 || count($requestedTimes) > 4) {
            throw new RuntimeException('The requested rolling timeline must contain between one and four cloud timestamps.');
        }
        $selectedTimestamps = [];
        $previousRequestedEpoch = null;
        foreach ($requestedTimes as $requestedTime) {
            $requestedDate = DateTimeImmutable::createFromFormat(
                '!Y-m-d\\TH:i:s\\Z',
                $requestedTime,
                new DateTimeZone('UTC')
            );
            if (!$requestedDate ||
                $requestedDate->format('Y-m-d\\TH:i:s\\Z') !== $requestedTime) {
                throw new RuntimeException('The requested rolling timeline contains an invalid UTC timestamp.');
            }
            $requestedEpoch = $requestedDate->getTimestamp();
            if (!isset($cloudTimestampSet[$requestedEpoch]) ||
                ($previousRequestedEpoch !== null && $previousRequestedEpoch - $requestedEpoch !== 3600)) {
                throw new RuntimeException('The requested rolling timeline must use available exact cloud observations one hour apart.');
            }
            $selectedTimestamps[] = $requestedEpoch;
            $previousRequestedEpoch = $requestedEpoch;
        }
    } else {
        $selectedTimestamps = $findCadenceSequence($cloudTimestampSet, $selectedCadenceSeconds);
        if ($selectedTimestamps === null) {
            $selectedCadenceSeconds = 1800;
            $selectedCadenceLabel = 'approximately-30-minute';
            $selectedTimestamps = $findCadenceSequence($cloudTimestampSet, $selectedCadenceSeconds);
        }
        if ($selectedTimestamps === null) {
            throw new RuntimeException(
                'Four genuine common cloud observations are not available at either 60-minute or 30-minute intervals.'
            );
        }
    }
    $rainCandidateEpochs = array_map('intval', array_keys($rainObservationTimestamps));
    $rainMatches = ObservedRainfallMatcher::match($selectedTimestamps, $rainCandidateEpochs, 3600);

    $frames = [];
    foreach ($selectedTimestamps as $slot => $selected) {
        $time = gmdate('Y-m-d\\TH:i:s\\Z', $selected);
        $frame = [
            'slot' => $slot,
            'type' => 'past',
            'time' => $time,
            'source' => 'EUMETSAT MSG satellite observation',
            'serverProxy' => true,
            'regionBounds' => $regionBounds,
            'precipitationAvailable' => isset($rainMatches[$selected]),
            'precipitationSource' => isset($rainMatches[$selected]) ? 'EUMETSAT WMS satellite imagery' : null,
            'precipitationObservationTime' => isset($rainMatches[$selected])
                ? gmdate('Y-m-d\\TH:i:s\\Z', $rainMatches[$selected]['timestamp'])
                : null,
            'precipitationAgeMinutes' => isset($rainMatches[$selected])
                ? (int)floor($rainMatches[$selected]['ageSeconds'] / 60)
                : null,
        ];
        if (isset($preparedFrameMarkers[$selected])) {
            // The generation changes only when the frame content is rebuilt.
            // Browsers can therefore retain old tiles until a new frame is ready.
            $frame['preparedAt'] = (string)$preparedFrameMarkers[$selected]['preparedAt'];
            $frame['cloudStyleVersion'] = (int)($preparedFrameMarkers[$selected]['cloudStyleVersion'] ?? 0);
        }
        $frames[] = $frame;
    }

    // Replace any earlier failure diagnostic after a successful catalogue and
    // prepared-frame check. Otherwise Admin keeps showing an obsolete failure
    // timestamp even though the public frames API is healthy again.
    try {
        $diagnosticPath = dirname(__DIR__, 2) . '/storage/eumetsat-api-diagnostic.json';
        $diagnosticDirectory = dirname($diagnosticPath);
        if (is_dir($diagnosticDirectory) || @mkdir($diagnosticDirectory, 0750, true)) {
            $diagnostic = [
                'status' => 'success',
                'checkedAt' => gmdate('c'),
                'locationId' => (int)$locationId,
                'message' => '',
            ];
            $temporary = $diagnosticPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
            $encoded = json_encode($diagnostic, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $encoded, LOCK_EX) === strlen($encoded)) @rename($temporary, $diagnosticPath);
            else @unlink($temporary);
        }
    } catch (Throwable) {}

    echo json_encode([
        'source' => 'EUMETSAT',
        'cadence' => $selectedCadenceLabel,
        'cadenceIntervalMinutes' => (int)($selectedCadenceSeconds / 60),
        'frames' => $frames,
        'refreshedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'diagnostics' => [
            'latestByLayer' => $layerLatestTimestamps,
            'latestCommon' => $commonLatestTimestamp,
            'latestCommonAgeMinutes' => max(0, (int)floor(($nowTimestamp - $latestObservation) / 60)),
            'rainMatches' => array_map(static fn(int $cloudEpoch, array $match): array => [
                'cloudTime' => gmdate('Y-m-d\\TH:i:s\\Z', $cloudEpoch),
                'rainTime' => gmdate('Y-m-d\\TH:i:s\\Z', $match['timestamp']),
                'ageMinutes' => (int)floor($match['ageSeconds'] / 60),
            ], array_keys($rainMatches), array_values($rainMatches)),
        ],
        'serverProxy' => true,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    // Keep the precise server-side reason in private storage for the authenticated
    // Admin diagnostics. The public API continues to return a generic message.
    try {
        $diagnosticPath = dirname(__DIR__, 2) . '/storage/eumetsat-api-diagnostic.json';
        $diagnosticDirectory = dirname($diagnosticPath);
        if (is_dir($diagnosticDirectory) || @mkdir($diagnosticDirectory, 0750, true)) {
            $diagnostic = [
                'checkedAt' => gmdate('c'),
                'locationId' => (int)$locationId,
                'message' => substr($error->getMessage(), 0, 700),
            ];
            $temporary = $diagnosticPath . '.' . bin2hex(random_bytes(5)) . '.tmp';
            $encoded = json_encode($diagnostic, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $encoded, LOCK_EX) === strlen($encoded)) @rename($temporary, $diagnosticPath);
            else @unlink($temporary);
        }
    } catch (Throwable) {}
    error_log('GaugeIQ EUMETSAT observation schedule failed: ' . $error->getMessage());


    http_response_code(503);
    $message = defined('GAUGEIQ_EUMETSAT_PREFETCH')
        ? $error->getMessage()
        : 'Observed EUMETSAT weather frames are temporarily unavailable. No model-frame fallback is provided.';
    echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES);
}
