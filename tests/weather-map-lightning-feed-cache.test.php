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
    str_contains($source, '$localOnly = true;') &&
    str_contains($source, '$payload = $localPayload;'),
    'Lightning API must serve only the locally published cache.'
);
$assert(
    !str_contains($source, 'raw.githubusercontent.com') &&
    !str_contains($source, 'curl_init(') &&
    !str_contains($source, "file_get_contents('https://"),
    'Lightning API must not contain a remote runtime feed fallback.'
);
$assert(
    str_contains($source, 'if ($payload === null)') &&
    str_contains($source, 'no remote runtime fallback is configured'),
    'Missing local lightning data must fail closed.'
);
$assert(
    str_contains($source, 'Freshness changes the indicator, not whether the previous good cache exists.') &&
    str_contains($source, '$feedStatus = $coverageIsFresh ?'),
    'A delayed refresh must continue serving the last locally published payload while reporting its freshness.'
);
$assert(
    str_contains($source, "'Cache-Control: no-store, max-age=0'"),
    'The browser-facing lightning response must not be cached as a stale feed.'
);
echo "Observed lightning feed cache tests passed.", PHP_EOL;
