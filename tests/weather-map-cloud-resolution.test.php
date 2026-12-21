<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../cron/prefetch-eumetsat-observations.php');
if (!is_string($source)) {
    throw new RuntimeException('Could not read the EUMETSAT prefetch script.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$assert(
    str_contains($source, '$requestSize = 1024;'),
    'Natural Colour Enhanced cloud imagery must be requested at 1024px.'
);
$assert(
    str_contains($source, '$expectedTilePixels = $variable === \'cloud_cover\' ? 1024 : 512;'),
    'Cloud mask tiles must use 1024px while native H60B precipitation remains at 512px.'
);
$assert(
    str_contains($source, ".cloud-colour-v13"),
    'The cloud processing marker must invalidate previously cached 512px cloud tiles.'
);
$assert(
    str_contains($source, "'width' => (string)$requestSize, 'height' => (string)$requestSize"),
    'The Natural Colour Enhanced WMS request must use its configured 1024px dimensions.'
);
echo "Weather-map cloud resolution tests passed.\\n";
