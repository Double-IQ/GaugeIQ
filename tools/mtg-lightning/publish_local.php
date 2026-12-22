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
    !isset($payload['generated_at'], $payload['source_coverage_start'], $payload['source_coverage_end'], $payload['detections']) ||
    !is_array($payload['detections']) ||
    !isset($payload['count']) ||
    !is_int($payload['count']) ||
    $payload['count'] !== count($payload['detections'])) {
    fwrite(STDERR, "Native MTG-LI decoder returned an invalid JSON schema or detection count.\n");
    exit(3);
}
try {
    $coverageEnd = new DateTimeImmutable((string)$payload['source_coverage_end']);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
} catch (Throwable) {
    fwrite(STDERR, "Native MTG-LI source coverage timestamp is invalid.\n");
    exit(3);
}
$age = $now->getTimestamp() - $coverageEnd->getTimestamp();
if ($age < -120 || $age > 45 * 60) {
    fwrite(STDERR, sprintf("Native MTG-LI source coverage is outside the 45-minute freshness window (%d seconds).\n", $age));
    exit(4);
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
