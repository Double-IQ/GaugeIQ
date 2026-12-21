<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/public/api/weather-map-frames.php');
$client = file_get_contents($root . '/public/js/admin-eumetsat-health.js');
if (!is_string($api) || !is_string($client)) {
    throw new RuntimeException('Could not read the EUMETSAT health implementation.');
}

$preparedCacheGate = "if (!defined('GAUGEIQ_EUMETSAT_PREFETCH') && !filter_var(\$_GET['diagnostics'] ?? false, FILTER_VALIDATE_BOOLEAN)) {";
if (!str_contains($api, $preparedCacheGate)) {
    throw new RuntimeException('The health diagnostics request must bypass the shared-timestamp prepared-cache response.');
}
if (!str_contains($api, "'latestByLayer' => \$layerLatestTimestamps")) {
    throw new RuntimeException('The health diagnostics must expose independent catalogue timestamps for each layer.');
}
if (!str_contains($api, "'catalogueCheckedAt' => gmdate")) {
    throw new RuntimeException('The health diagnostics must report when the cached catalogue snapshot was obtained.');
}
if (!str_contains($client, "'&diagnostics=1'")) {
    throw new RuntimeException('The admin health panel must request independent feed diagnostics.');
}
if (!str_contains($client, "schedule?.catalogueCheckedAt || schedule?.refreshedAt")) {
    throw new RuntimeException('The health panel must display the catalogue snapshot time, not just response time.');
}

echo "EUMETSAT health reports independent cloud and H60B catalogue timestamps.\\n";
