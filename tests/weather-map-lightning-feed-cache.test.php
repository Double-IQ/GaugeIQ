<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../public/api/weather-map-lightning.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read the observed lightning API.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$assert(
    str_contains($source, "data/latest.json?v=' . gmdate('YmdHi')"),
    'Lightning source requests must use a minute-versioned URL so stale raw-content CDN responses are not reused.'
);
$assert(
    str_contains($source, "'Cache-Control: no-cache'") &&
    str_contains($source, "'Pragma: no-cache'"),
    'Lightning upstream requests must explicitly revalidate cached content.'
);
$assert(
    str_contains($source, "'Cache-Control: no-store, max-age=0'"),
    'The browser-facing lightning response must not be cached as a stale feed.'
);
$assert(
    str_contains($source, "['observed_feeds']['lightning']['local_only']"),
    'Lightning API must expose an explicit local-only cutover switch.'
);
$assert(
    str_contains($source, '$localCoverageIsFresh ? $localPayload : null') &&
    str_contains($source, 'Prefer a fresh cPanel-published observation'),
    'A fresh cPanel MTG-LI payload must be preferred for its full source-coverage window, not only 120 seconds after file modification.'
);
$assert(
    str_contains($source, 'if ($payload === null && $localOnly)') &&
    str_contains($source, 'The local observed lightning feed is not available yet.'),
    'Local-only mode must fail closed when the cPanel cache is missing instead of falling back to GitHub.'
);
$assert(
    str_contains($source, 'if ($localOnly && !$coverageIsFresh)') &&
    str_contains($source, 'The local observed lightning feed is stale; waiting for a successful cPanel refresh.'),
    'Local-only mode must fail closed on stale source coverage instead of serving an old local payload indefinitely.'
);
echo "Observed lightning feed cache tests passed.\n";
