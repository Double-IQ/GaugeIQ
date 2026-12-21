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
echo "Observed lightning feed cache tests passed.\\n";
