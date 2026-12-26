<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/public/api/weather-map-lightning.php');
$config = file_get_contents($root . '/config/config.example.php');
$readme = file_get_contents($root . '/tools/mtg-lightning/README.md');
$runtimeCheck = file_get_contents($root . '/tools/observed-feeds/check-cpanel-runtime.sh');
if (!is_string($api) || !is_string($config) || !is_string($readme) || !is_string($runtimeCheck)) {
    throw new RuntimeException('Could not read lightning runtime configuration.');
}
if (!str_contains($api, '$localOnly = true;')) {
    throw new RuntimeException('Lightning API must enforce local-only runtime acquisition.');
}
if (str_contains($api, 'raw.githubusercontent.com') ||
    str_contains($api, 'github.com/Double-IQ/GaugeIQ/lightning-data')) {
    throw new RuntimeException('Lightning API must not contain a GitHub runtime feed fallback.');
}
if (str_contains($api, 'The local observed lightning feed is stale; waiting for a successful cPanel refresh.')) {
    throw new RuntimeException('A delayed refresh must not discard the last locally published lightning payload.');
}
if (str_contains($config, 'observed_feeds') || str_contains($config, 'local_only')) {
    throw new RuntimeException('The obsolete lightning local-only switch must not remain in example configuration.');
}
echo "PASS: lightning runtime has no GitHub data fallback.\n";
