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
    foreach (['msg_fes:h60b', 'msg_fes:clm'] as $layerName) {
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

    $commonTimes = array_intersect_key($layerTimes[0], $layerTimes[1]);
    if ($commonTimes === []) throw new RuntimeException('EUMETSAT precipitation and cloud observations have no common timestamps.');
    $availableTimes = array_map('intval', array_keys($commonTimes));
    sort($availableTimes, SORT_NUMERIC);

    // Diagnostics report the newest common catalogue observation, but public
    // clients must only be given frames that are already fully prepared.
    // This keeps the previous complete six-frame animation visible while a
    // newer pair of observations and its interpolated frames are prepared.
    $eligibleTimes = array_values(array_filter(
        $availableTimes,
        static fn(int $timestamp): bool => $timestamp <= $nowTimestamp
    ));
    if ($eligibleTimes === []) {
        throw new RuntimeException('EUMETSAT has no completed common observation available for both weather layers.');
    }
    $latestObservation = max($eligibleTimes);
    $commonLatestTimestamp = gmdate('Y-m-d\\TH:i:s\\Z', $latestObservation);

    // Public clients use the last atomically published six-frame animation.
    // The prefetch job bypasses this branch and receives only its two genuine
    // observation endpoints below. If no six-frame manifest exists yet, retain
    // the legacy four-observation response until the first animation is built.
    if (!defined('GAUGEIQ_EUMETSAT_PREFETCH')) {
        $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
        $animationManifestPath = $directory . '/prepared/animation-' . $regionHash . '.json';
        if (is_file($animationManifestPath)) {
            $animationManifest = json_decode((string)file_get_contents($animationManifestPath), true);
            $manifestFrames = is_array($animationManifest['frames'] ?? null)
                ? $animationManifest['frames'] : [];
            $generation = (string)($animationManifest['generation'] ?? '');
            $validManifest = count($manifestFrames) === 6 &&
                preg_match('/^[a-f0-9]{24}$/', $generation) === 1 &&
                is_file($directory . '/prepared/animation-' . $regionHash . '-' . $generation . '.json') &&
                ($animationManifest['bounds'] ?? null) === $regionBounds;
            if ($validManifest) {
                $publicFrames = [];
                foreach ($manifestFrames as $manifestFrame) {
                    $frameTime = (string)($manifestFrame['time'] ?? '');
                    $frameDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $frameTime, new DateTimeZone('UTC'));
                    if (!$frameDate || $frameDate->format('Y-m-d\\TH:i:s\\Z') !== $frameTime ||
                        (string)($manifestFrame['preparedAt'] ?? '') !== $generation) {
                        $validManifest = false;
                        break;
                    }
                    $publicFrames[] = [
                        'slot' => (int)($manifestFrame['slot'] ?? count($publicFrames)),
                        'type' => 'past',
                        'time' => $frameTime,
                        'source' => 'EUMETSAT MSG satellite observation and server interpolation',
                        'serverProxy' => true,
                        'regionBounds' => $regionBounds,
                        'preparedAt' => $generation,
                        'cloudStyleVersion' => 11,
                    ];
                }
                if ($validManifest && count($publicFrames) === 6) {
                    // Keep Admin's API diagnostic aligned with this successful
                    // catalogue check instead of leaving an older failure visible.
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
                            $encodedDiagnostic = json_encode($diagnostic, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                            if (file_put_contents($temporary, $encodedDiagnostic, LOCK_EX) === strlen($encodedDiagnostic)) {
                                @rename($temporary, $diagnosticPath);
                            } else {
                                @unlink($temporary);
                            }
                        }
                    } catch (Throwable) {}

                    echo json_encode([
                        'source' => 'EUMETSAT',
                        'cadence' => 'approximately-12-minute',
                        'frames' => $publicFrames,
                        'refreshedAt' => gmdate('Y-m-d\\TH:i:s\\Z'),
                        'diagnostics' => [
                            'latestByLayer' => $layerLatestTimestamps,
                            'latestCommon' => $commonLatestTimestamp,
                            'latestCommonAgeMinutes' => max(0, (int)floor(($nowTimestamp - $latestObservation) / 60)),
                        ],
                        'serverProxy' => true,
                    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    exit;
                }
            }
        }
    }

    $preparedFrameMarkers = [];
    if (PHP_SAPI !== 'cli' && !defined('GAUGEIQ_EUMETSAT_PREFETCH')) {
        $preparedDirectory = $directory . '/prepared';
        $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
        $eligibleTimes = array_values(array_filter(
            $eligibleTimes,
            static function (int $timestamp) use ($preparedDirectory, $regionHash, &$preparedFrameMarkers): bool {
                $time = gmdate('Y-m-d\\TH:i:s\\Z', $timestamp);
                $marker = $preparedDirectory . '/' . hash('sha256', $time . '|' . $regionHash) . '.json';
                if (!is_file($marker)) return false;
                $markerData = json_decode((string)file_get_contents($marker), true);
                if (!is_array($markerData) || ($markerData['time'] ?? '') !== $time ||
                    empty($markerData['preparedAt']) ||
                    (int)($markerData['minZoom'] ?? 0) !== 2 ||
                    (int)($markerData['maxZoom'] ?? 0) !== 4) {
                    return false;
                }
                $preparedFrameMarkers[$timestamp] = $markerData;
                return true;
            }
        ));
        if ($eligibleTimes === []) {
            throw new RuntimeException('No fully prepared EUMETSAT observation frames are currently available.');
        }
    }

    // The prefetcher selects only the two genuine endpoints for a one-hour
    // animation. Public clients use a published six-frame manifest when one
    // exists, with the legacy four-observation schedule retained during rollout.
    $latestPreparedObservation = max($eligibleTimes);
    $frames = [];
    $previousSelected = $latestPreparedObservation + 1;
    $maximumOffsetSeconds = defined('GAUGEIQ_EUMETSAT_PREFETCH') ? 15 * 60 : 30 * 60;
    $requiredFrameCount = defined('GAUGEIQ_EUMETSAT_PREFETCH') ? 2 : 4;
    for ($slot = 0; $slot < $requiredFrameCount; $slot++) {
        $target = $latestPreparedObservation - ($slot * 3600);
        $selected = null;
        $smallestOffset = PHP_INT_MAX;
        foreach ($eligibleTimes as $candidate) {
            if ($candidate >= $previousSelected) continue;
            $offset = abs($candidate - $target);
            if ($offset < $smallestOffset) {
                $smallestOffset = $offset;
                $selected = $candidate;
            }
        }
        if ($selected === null || $smallestOffset > $maximumOffsetSeconds) {
            throw new RuntimeException(
                $requiredFrameCount === 2
                    ? 'Two fully prepared EUMETSAT observations approximately one hour apart are not yet available.'
                    : 'Four fully prepared EUMETSAT observations spaced approximately one hour apart are not yet available.'
            );
        }
        $time = gmdate('Y-m-d\\TH:i:s\\Z', $selected);
        $frame = [
            'slot' => $slot,
            'type' => 'past',
            'time' => $time,
            'source' => 'EUMETSAT MSG satellite observation',
            'serverProxy' => true,
            'regionBounds' => $regionBounds,
        ];
        if (isset($preparedFrameMarkers[$selected])) {
            // The generation changes only when the frame content is rebuilt.
            // Browsers can therefore retain old tiles until a new frame is ready.
            $frame['preparedAt'] = (string)$preparedFrameMarkers[$selected]['preparedAt'];
            $frame['cloudStyleVersion'] = (int)($preparedFrameMarkers[$selected]['cloudStyleVersion'] ?? 0);
        }
        $frames[] = $frame;
        $previousSelected = $selected;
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
        'cadence' => 'approximately-hourly',
        'frames' => $frames,
        'refreshedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'diagnostics' => [
            'latestByLayer' => $layerLatestTimestamps,
            'latestCommon' => $commonLatestTimestamp,
            'latestCommonAgeMinutes' => max(0, (int)floor(($nowTimestamp - $latestObservation) / 60)),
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

    // A catalogue outage must not make a previously published animation
    // disappear, including after the user reopens the app. Return the last
    // complete generation when the live catalogue cannot be checked.
    if (!defined('GAUGEIQ_EUMETSAT_PREFETCH') &&
        isset($directory, $regionBounds) && is_array($regionBounds)) {
        try {
            $regionHash = hash('sha256', json_encode($regionBounds, JSON_THROW_ON_ERROR));
            $lastManifestPath = $directory . '/prepared/animation-' . $regionHash . '.json';
            $lastManifest = is_file($lastManifestPath)
                ? json_decode((string)file_get_contents($lastManifestPath), true)
                : null;
            $lastFrames = is_array($lastManifest['frames'] ?? null) ? $lastManifest['frames'] : [];
            $lastGeneration = (string)($lastManifest['generation'] ?? '');
            if (count($lastFrames) === 6 &&
                preg_match('/^[a-f0-9]{24}$/', $lastGeneration) === 1 &&
                is_file($directory . '/prepared/animation-' . $regionHash . '-' . $lastGeneration . '.json') &&
                ($lastManifest['bounds'] ?? null) === $regionBounds) {
                $fallbackFrames = [];
                foreach ($lastFrames as $lastFrame) {
                    $lastTime = (string)($lastFrame['time'] ?? '');
                    $lastDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $lastTime, new DateTimeZone('UTC'));
                    if (!$lastDate || $lastDate->format('Y-m-d\\TH:i:s\\Z') !== $lastTime ||
                        (string)($lastFrame['preparedAt'] ?? '') !== $lastGeneration) {
                        $fallbackFrames = [];
                        break;
                    }
                    $fallbackFrames[] = [
                        'slot' => (int)($lastFrame['slot'] ?? count($fallbackFrames)),
                        'type' => 'past',
                        'time' => $lastTime,
                        'source' => 'Last complete EUMETSAT animation',
                        'serverProxy' => true,
                        'regionBounds' => $regionBounds,
                        'preparedAt' => $lastGeneration,
                        'cloudStyleVersion' => 11,
                    ];
                }
                if (count($fallbackFrames) === 6) {
                    http_response_code(200);
                    echo json_encode([
                        'source' => 'EUMETSAT',
                        'cadence' => 'approximately-12-minute',
                        'frames' => $fallbackFrames,
                        'refreshedAt' => (string)($lastManifest['createdAt'] ?? gmdate('Y-m-d\\TH:i:s\\Z')),
                        'diagnostics' => [
                            'latestByLayer' => [],
                            'latestCommon' => (string)($lastManifest['endTime'] ?? ''),
                            'latestCommonAgeMinutes' => isset($lastManifest['endTime'])
                                ? max(0, (int)floor((time() - strtotime((string)$lastManifest['endTime'])) / 60))
                                : null,
                        ],
                        'serverProxy' => true,
                        'usingLastCompleteAnimation' => true,
                    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    exit;
                }
            }
        } catch (Throwable $fallbackError) {
            error_log('GaugeIQ could not read the last complete animation: ' . $fallbackError->getMessage());
        }
    }

    http_response_code(503);
    $message = defined('GAUGEIQ_EUMETSAT_PREFETCH')
        ? $error->getMessage()
        : 'Observed EUMETSAT weather frames are temporarily unavailable. No model-frame fallback is provided.';
    echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES);
}
