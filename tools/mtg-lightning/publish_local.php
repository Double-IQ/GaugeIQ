<?php
declare(strict_types=1);

/**
 * Validate native MTG-LI output and atomically publish latest.json.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php publish_local.php STAGED_JSON DESTINATION_DIR\n");
    exit(2);
}
$source = $argv[1];
$destination = $argv[2];
if (!is_file($source) || !is_readable($source)) {
    fwrite(STDERR, "Native MTG-LI staged JSON is missing or unreadable.\n");
    exit(2);
}
$raw = file_get_contents($source);
if (!is_string($raw) || $raw === '') {
    fwrite(STDERR, "Native MTG-LI staged JSON is empty.\n");
    exit(2);
}
$payload = json_decode($raw, true);
if (!is_array($payload) ||
    ($payload['schema_version'] ?? null) !== 1 ||
    !isset($payload['generated_at'], $payload['source_coverage_start'], $payload['source_coverage_end'], $payload['detections']) ||
    !is_array($payload['detections']) ||
    !isset($payload['count']) ||
    !is_int($payload['count']) ||
    $payload['count'] !== count($payload['detections']) ||
    $payload['count'] > 50000) {
    fwrite(STDERR, "Native MTG-LI decoder returned an invalid JSON schema or detection count.\n");
    exit(3);
}

/** Parse only explicit UTC timestamps emitted by the native decoder. */
$parseUtc = static function (mixed $value, bool $milliseconds = false): ?DateTimeImmutable {
    if (!is_string($value)) {
        return null;
    }
    $fraction = $milliseconds ? '(?:\\.[0-9]{1,6})?' : '';
    if (preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}' . $fraction . 'Z$/D', $value) !== 1) {
        return null;
    }
    try {
        return new DateTimeImmutable($value);
    } catch (Throwable) {
        return null;
    }
};

$generatedAt = $parseUtc($payload['generated_at']);
$coverageStart = $parseUtc($payload['source_coverage_start']);
$coverageEnd = $parseUtc($payload['source_coverage_end']);
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
if ($generatedAt === null || $coverageStart === null || $coverageEnd === null ||
    $coverageStart > $coverageEnd ||
    $generatedAt->getTimestamp() < $coverageEnd->getTimestamp() - 120 ||
    $generatedAt->getTimestamp() > $now->getTimestamp() + 120) {
    fwrite(STDERR, "Native MTG-LI generation or source coverage timestamps are invalid or inconsistent.\n");
    exit(3);
}

$age = $now->getTimestamp() - $coverageEnd->getTimestamp();
if ($age < -120 || $age > 45 * 60) {
    fwrite(STDERR, sprintf("Native MTG-LI source coverage is outside the 45-minute freshness window (%d seconds).\n", $age));
    exit(4);
}

$seenIds = [];
foreach ($payload['detections'] as $index => $detection) {
    if (!is_array($detection) ||
        !isset($detection['id'], $detection['time'], $detection['latitude'], $detection['longitude']) ||
        !is_string($detection['id']) ||
        $detection['id'] === '' ||
        strlen($detection['id']) > 256 ||
        isset($seenIds[$detection['id']]) ||
        (!is_int($detection['latitude']) && !is_float($detection['latitude'])) ||
        (!is_int($detection['longitude']) && !is_float($detection['longitude'])) ||
        !is_finite((float)$detection['latitude']) ||
        !is_finite((float)$detection['longitude']) ||
        $detection['latitude'] < -90 || $detection['latitude'] > 90 ||
        $detection['longitude'] < -180 || $detection['longitude'] > 180) {
        fwrite(STDERR, sprintf("Native MTG-LI detection %d has an invalid identity or coordinate.\n", $index));
        exit(3);
    }
    $detectionTime = $parseUtc($detection['time'], true);
    if ($detectionTime === null ||
        $detectionTime < $coverageStart->modify('-60 seconds') ||
        $detectionTime > $coverageEnd->modify('+60 seconds')) {
        fwrite(STDERR, sprintf("Native MTG-LI detection %d has an invalid or out-of-coverage timestamp.\n", $index));
        exit(3);
    }
    if (array_key_exists('radiance', $detection) &&
        ((!is_int($detection['radiance']) && !is_float($detection['radiance'])) ||
            !is_finite((float)$detection['radiance']))) {
        fwrite(STDERR, sprintf("Native MTG-LI detection %d has an invalid radiance value.\n", $index));
        exit(3);
    }
    $seenIds[$detection['id']] = true;
}

if (!is_dir($destination) && !mkdir($destination, 0750, true) && !is_dir($destination)) {
    fwrite(STDERR, "Could not create MTG-LI cache directory.\n");
    exit(5);
}
if (!is_writable($destination)) {
    fwrite(STDERR, "MTG-LI cache directory is not writable.\n");
    exit(5);
}
$target = rtrim($destination, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'latest.json';
$temp = $target . '.tmp.' . bin2hex(random_bytes(6));
$written = file_put_contents($temp, $raw, LOCK_EX);
if ($written !== strlen($raw)) {
    @unlink($temp);
    fwrite(STDERR, "Could not write complete MTG-LI staged payload.\n");
    exit(6);
}
$stream = fopen($temp, 'rb');
if (is_resource($stream)) {
    if (function_exists('fsync')) {
        fsync($stream);
    }
    fclose($stream);
}
if (!@rename($temp, $target)) {
    @unlink($temp);
    fwrite(STDERR, "Atomic MTG-LI cache publication failed.\n");
    exit(6);
}
printf(
    "Published local MTG-LI coverage through %s: %d flashes.\n",
    (string)$payload['source_coverage_end'],
    $payload['count']
);
