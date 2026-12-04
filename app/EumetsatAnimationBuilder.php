<?php
declare(strict_types=1);

/**
 * Build a six-step, one-hour animation from two synchronised EUMETSAT
 * observations. The previous manifest is never replaced until every tile
 * for all six frames has been written and verified.
 */
final class EumetsatAnimationBuilder
{
    public static function build(
        string $cacheRoot,
        string $regionHash,
        array $bounds,
        array $endpoints,
        array $tileCoverage,
        callable $onProgress
    ): array {
        if (count($endpoints) !== 2) {
            throw new RuntimeException('Exactly two synchronised EUMETSAT observations are required.');
        }

        usort($endpoints, static fn(array $a, array $b): int =>
            strcmp((string)($a['time'] ?? ''), (string)($b['time'] ?? ''))
        );
        $startTime = (string)($endpoints[0]['time'] ?? '');
        $endTime = (string)($endpoints[1]['time'] ?? '');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $startTime, new DateTimeZone('UTC'));
        $end = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $endTime, new DateTimeZone('UTC'));
        if (!$start || !$end || $end <= $start) {
            throw new RuntimeException('The two EUMETSAT animation endpoints are invalid or out of order.');
        }
        $duration = $end->getTimestamp() - $start->getTimestamp();
        if ($duration < 45 * 60 || $duration > 75 * 60) {
            throw new RuntimeException('The two EUMETSAT observations are not close enough to a one-hour animation window.');
        }

        $generation = substr(hash('sha256',
            $regionHash . '|' . $startTime . '|' . $endTime . '|' .
            (string)($endpoints[0]['preparedAt'] ?? '') . '|' .
            (string)($endpoints[1]['preparedAt'] ?? '') . '|animation-v2'
        ), 0, 24);
        $regionDirectory = rtrim($cacheRoot, '/') . '/' . $regionHash;
        $preparedDirectory = rtrim($cacheRoot, '/') . '/prepared';
        $currentPath = $preparedDirectory . '/animation-' . $regionHash . '.json';
        $existingManifest = is_file($currentPath)
            ? json_decode((string)file_get_contents($currentPath), true)
            : null;

        // If this exact pair of observations already has a complete published
        // generation, keep it and avoid repeating the image interpolation on
        // every hourly run when EUMETSAT has not supplied anything newer.
        if (is_array($existingManifest) &&
            (string)($existingManifest['generation'] ?? '') === $generation &&
            is_file($preparedDirectory . '/animation-' . $regionHash . '-' . $generation . '.json') &&
            count(is_array($existingManifest['frames'] ?? null) ? $existingManifest['frames'] : []) === 6) {
            $complete = true;
            foreach ($existingManifest['frames'] as $existingFrame) {
                $relative = (string)($existingFrame['cachePath'] ?? '');
                if (preg_match('~^animations/' . preg_quote($generation, '~') . '/frame-[0-5]$~', $relative) !== 1) {
                    $complete = false;
                    break;
                }
                foreach (['cloud_cover', 'precipitation'] as $variable) {
                    foreach ($tileCoverage as $coverage) {
                        $z = (int)$coverage['zoom'];
                        for ($x = (int)$coverage['xMin']; $x <= (int)$coverage['xMax']; $x++) {
                            for ($y = (int)$coverage['yMin']; $y <= (int)$coverage['yMax']; $y++) {
                                $tilePath = $regionDirectory . '/' . $relative . '/' . $variable .
                                    '/' . $z . '/' . $x . '/' . $y . '.png';
                                if (!is_file($tilePath) || (int)(filesize($tilePath) ?: 0) <= 8 ||
                                    file_get_contents($tilePath, false, null, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                                    $complete = false;
                                    break 4;
                                }
                            }
                        }
                    }
                    if (!$complete) break;
                }
                if (!$complete) break;
            }
            if ($complete) return $existingManifest;

            // Repair into a new isolated generation. Never overwrite tiles
            // referenced by the currently published manifest in place.
            $generation = substr(hash('sha256', $generation . '|repair|' . bin2hex(random_bytes(8))), 0, 24);
        }
        if (is_array($existingManifest) &&
            (string)($existingManifest['generation'] ?? '') === $generation &&
            (!is_file($preparedDirectory . '/animation-' . $regionHash . '-' . $generation . '.json') ||
                count(is_array($existingManifest['frames'] ?? null) ? $existingManifest['frames'] : []) !== 6)) {
            // A broken or incomplete current manifest must be replaced through
            // a fresh directory, never repaired in place while clients use it.
            $generation = substr(hash('sha256', $generation . '|repair|' . bin2hex(random_bytes(8))), 0, 24);
        }

        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            throw new RuntimeException('PHP GD is required to generate interpolated EUMETSAT frames.');
        }

        $generationDirectory = $regionDirectory . '/animations/' . $generation;
        if (!is_dir($generationDirectory) &&
            !mkdir($generationDirectory, 0750, true) && !is_dir($generationDirectory)) {
            throw new RuntimeException('Could not create the EUMETSAT animation cache directory.');
        }

        $tileTotal = 0;
        foreach ($tileCoverage as $coverage) $tileTotal += (int)($coverage['tileCount'] ?? 0);
        if ($tileTotal < 1) throw new RuntimeException('The EUMETSAT animation tile coverage is empty.');
        $totalFiles = $tileTotal * 2 * 6;
        $completedFiles = 0;
        $variables = ['cloud_cover', 'precipitation'];
        $frameManifest = [];
        $motionCache = [];

        for ($slot = 0; $slot < 6; $slot++) {
            $fraction = $slot / 5;
            $frameTimestamp = $slot === 0 ? $start->getTimestamp()
                : ($slot === 5 ? $end->getTimestamp()
                    : $start->getTimestamp() + (int)round($duration * $fraction));
            $frameTime = gmdate('Y-m-d\TH:i:s\Z', $frameTimestamp);
            $relativeFramePath = 'animations/' . $generation . '/frame-' . $slot;
            $frameDirectory = $regionDirectory . '/' . $relativeFramePath;
            if (!is_dir($frameDirectory) &&
                !mkdir($frameDirectory, 0750, true) && !is_dir($frameDirectory)) {
                throw new RuntimeException('Could not create an EUMETSAT animation frame directory.');
            }

            foreach ($variables as $variable) {
                foreach ($tileCoverage as $coverage) {
                    $z = (int)$coverage['zoom'];
                    for ($x = (int)$coverage['xMin']; $x <= (int)$coverage['xMax']; $x++) {
                        for ($y = (int)$coverage['yMin']; $y <= (int)$coverage['yMax']; $y++) {
                            $tileRelative = '/' . $variable . '/' . $z . '/' . $x . '/' . $y . '.png';
                            $targetDirectory = $frameDirectory . '/' . $variable . '/' . $z . '/' . $x;
                            if (!is_dir($targetDirectory) &&
                                !mkdir($targetDirectory, 0750, true) && !is_dir($targetDirectory)) {
                                throw new RuntimeException('Could not create an interpolated EUMETSAT tile directory.');
                            }
                            $targetPath = $targetDirectory . '/' . $y . '.png';

                            if ($slot === 0 || $slot === 5) {
                                $endpointIndex = $slot === 0 ? 0 : 1;
                                $endpointDate = DateTimeImmutable::createFromFormat(
                                    '!Y-m-d\TH:i:s\Z',
                                    (string)$endpoints[$endpointIndex]['time'],
                                    new DateTimeZone('UTC')
                                );
                                if (!$endpointDate) throw new RuntimeException('Invalid EUMETSAT endpoint date.');
                                $sourcePath = $regionDirectory . '/' . $endpointDate->format('YmdHi') .
                                    $tileRelative;
                                $source = is_file($sourcePath) ? file_get_contents($sourcePath) : false;
                                if (!is_string($source) || substr($source, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                                    throw new RuntimeException('Missing endpoint tile for animation frame ' .
                                        $slot . ': ' . $z . '/' . $x . '/' . $y . ' (' . $variable . ').');
                                }
                                self::writeAtomically($targetPath, $source);
                            } else {
                                $firstDate = DateTimeImmutable::createFromFormat(
                                    '!Y-m-d\TH:i:s\Z',
                                    (string)$endpoints[0]['time'],
                                    new DateTimeZone('UTC')
                                );
                                $secondDate = DateTimeImmutable::createFromFormat(
                                    '!Y-m-d\TH:i:s\Z',
                                    (string)$endpoints[1]['time'],
                                    new DateTimeZone('UTC')
                                );
                                if (!$firstDate || !$secondDate) throw new RuntimeException('Invalid animation endpoint date.');
                                $firstPath = $regionDirectory . '/' . $firstDate->format('YmdHi') . $tileRelative;
                                $secondPath = $regionDirectory . '/' . $secondDate->format('YmdHi') . $tileRelative;
                                $firstPng = is_file($firstPath) ? file_get_contents($firstPath) : false;
                                $secondPng = is_file($secondPath) ? file_get_contents($secondPath) : false;
                                if (!is_string($firstPng) || !is_string($secondPng)) {
                                    throw new RuntimeException('An endpoint tile is missing during interpolation.');
                                }
                                // Estimate the dominant displacement from the two
                                // observed alpha masks once per tile/layer. Move both
                                // endpoints toward a common intermediate position before
                                // blending, so cloud/rain structures travel instead of
                                // appearing as two translucent copies.
                                $motionKey = $variable . $tileRelative;
                                if (!isset($motionCache[$motionKey])) {
                                    $motionCache[$motionKey] = self::estimateTranslation($firstPng, $secondPng);
                                }
                                [$motionX, $motionY] = $motionCache[$motionKey];
                                $png = self::blendPng($firstPng, $secondPng, $fraction, $motionX, $motionY);
                                self::writeAtomically($targetPath, $png);
                            }

                            $signature = is_file($targetPath)
                                ? file_get_contents($targetPath, false, null, 0, 8)
                                : false;
                            if ($signature !== "\x89PNG\r\n\x1a\n") {
                                throw new RuntimeException('An EUMETSAT animation tile failed verification.');
                            }
                            $completedFiles++;
                            $onProgress($completedFiles, $totalFiles, $slot, $variable, $z . '/' . $x . '/' . $y);
                        }
                    }
                }
            }

            $frameManifest[] = [
                'slot' => $slot,
                'type' => 'past',
                'time' => $frameTime,
                'cachePath' => $relativeFramePath,
                'preparedAt' => $generation,
            ];
        }

        $manifest = [
            'version' => 2,
            'generation' => $generation,
            'createdAt' => gmdate('c'),
            'bounds' => $bounds,
            'startTime' => $startTime,
            'endTime' => $endTime,
            'sourceObservationCount' => 2,
            'interpolatedFrameCount' => 4,
            'frames' => $frameManifest,
        ];

        $preparedDirectory = rtrim($cacheRoot, '/') . '/prepared';
        if (!is_dir($preparedDirectory) &&
            !mkdir($preparedDirectory, 0750, true) && !is_dir($preparedDirectory)) {
            throw new RuntimeException('Could not create the EUMETSAT animation manifest directory.');
        }
        $encoded = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $archivePath = $preparedDirectory . '/animation-' . $regionHash . '-' . $generation . '.json';
        $currentPath = $preparedDirectory . '/animation-' . $regionHash . '.json';
        $previousManifest = is_file($currentPath)
            ? json_decode((string)file_get_contents($currentPath), true)
            : null;
        $previousGeneration = is_array($previousManifest)
            ? (string)($previousManifest['generation'] ?? '')
            : '';
        self::writeAtomically($archivePath, $encoded);
        // This pointer is the sole publication step. The previous complete
        // animation remains authoritative until this atomic rename succeeds.
        self::writeAtomically($currentPath, $encoded);

        // Retain the current and previously published complete generations so
        // already-open clients can finish loading old frame URLs. Failed,
        // unpublished generations must never displace the current generation.
        $animationRoot = $regionDirectory . '/animations';
        $generations = [];
        if (is_dir($animationRoot)) {
            foreach (new DirectoryIterator($animationRoot) as $entry) {
                if (!$entry->isDot() && $entry->isDir() &&
                    preg_match('/^[a-f0-9]{24}$/', $entry->getFilename())) {
                    $generations[$entry->getFilename()] = true;
                }
            }
        }
        $keep = array_values(array_unique(array_filter(
            [$generation, $previousGeneration],
            static fn(string $value): bool => $value !== '' && isset($generations[$value])
        )));
        foreach (array_keys($generations) as $oldGeneration) {
            if (in_array($oldGeneration, $keep, true)) continue;
            $oldDirectory = $animationRoot . '/' . $oldGeneration;
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($oldDirectory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $entry) {
                if ($entry->isDir()) @rmdir($entry->getPathname());
                else @unlink($entry->getPathname());
            }
            @rmdir($oldDirectory);
            @unlink($preparedDirectory . '/animation-' . $regionHash . '-' . $oldGeneration . '.json');
        }

        return $manifest;
    }

    private static function writeAtomically(string $path, string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents) ||
            !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Could not atomically write an EUMETSAT animation file.');
        }
    }

    /**
     * Estimate the dominant tile displacement from downsampled alpha masks.
     * This is deliberately bounded and conservative: if there is too little
     * moving texture or no clear improvement over a stationary match, return
     * zero motion rather than inventing a direction.
     *
     * @return array{0: float, 1: float}
     */
    private static function estimateTranslation(string $firstPng, string $secondPng): array
    {
        $first = @imagecreatefromstring($firstPng);
        $second = @imagecreatefromstring($secondPng);
        if ($first === false || $second === false) {
            if ($first !== false) imagedestroy($first);
            if ($second !== false) imagedestroy($second);
            return [0.0, 0.0];
        }

        $width = imagesx($first);
        $height = imagesy($first);
        if ($width !== imagesx($second) || $height !== imagesy($second) || $width < 32 || $height < 32) {
            imagedestroy($first);
            imagedestroy($second);
            return [0.0, 0.0];
        }

        $sampleSize = 32;
        $smallA = imagecreatetruecolor($sampleSize, $sampleSize);
        $smallB = imagecreatetruecolor($sampleSize, $sampleSize);
        foreach ([$smallA, $smallB] as $small) {
            imagealphablending($small, false);
            imagesavealpha($small, true);
            $clear = imagecolorallocatealpha($small, 0, 0, 0, 127);
            imagefill($small, 0, 0, $clear);
        }
        imagecopyresampled($smallA, $first, 0, 0, 0, 0, $sampleSize, $sampleSize, $width, $height);
        imagecopyresampled($smallB, $second, 0, 0, 0, 0, $sampleSize, $sampleSize, $width, $height);

        $best = null;
        $stationaryScore = null;
        $bestDx = 0;
        $bestDy = 0;
        $limit = 6;
        for ($dy = -$limit; $dy <= $limit; $dy++) {
            for ($dx = -$limit; $dx <= $limit; $dx++) {
                $score = 0.0;
                $samples = 0;
                for ($y = $limit; $y < $sampleSize - $limit; $y++) {
                    for ($x = $limit; $x < $sampleSize - $limit; $x++) {
                        $a = imagecolorsforindex($smallA, imagecolorat($smallA, $x, $y));
                        $b = imagecolorsforindex($smallB, imagecolorat($smallB, $x + $dx, $y + $dy));
                        $alphaA = 127 - (int)$a['alpha'];
                        $alphaB = 127 - (int)$b['alpha'];
                        if ($alphaA < 4 && $alphaB < 4) continue;
                        $score += abs($alphaA - $alphaB);
                        $samples++;
                    }
                }
                if ($samples < 12) continue;
                $score /= $samples;
                if ($dx === 0 && $dy === 0) $stationaryScore = $score;
                if ($best === null || $score < $best) {
                    $best = $score;
                    $bestDx = $dx;
                    $bestDy = $dy;
                }
            }
        }

        imagedestroy($smallA);
        imagedestroy($smallB);
        imagedestroy($first);
        imagedestroy($second);

        // Reject ambiguous and edge-of-search matches. A weak estimate is
        // worse than a stationary frame, especially on mostly clear tiles.
        if ($best === null || $stationaryScore === null ||
            ($bestDx === 0 && $bestDy === 0) ||
            abs($bestDx) === $limit || abs($bestDy) === $limit ||
            $best >= $stationaryScore * 0.94) {
            return [0.0, 0.0];
        }

        return [
            $bestDx * ($width / $sampleSize),
            $bestDy * ($height / $sampleSize),
        ];
    }

    private static function blendPng(
        string $firstPng,
        string $secondPng,
        float $fraction,
        float $motionX = 0.0,
        float $motionY = 0.0
    ): string {

        $first = @imagecreatefromstring($firstPng);
        $second = @imagecreatefromstring($secondPng);
        if ($first === false || $second === false) {
            if ($first !== false) imagedestroy($first);
            if ($second !== false) imagedestroy($second);
            throw new RuntimeException('Could not decode an EUMETSAT endpoint PNG for interpolation.');
        }
        $width = imagesx($first);
        $height = imagesy($first);
        if (imagesx($second) !== $width || imagesy($second) !== $height) {
            imagedestroy($first);
            imagedestroy($second);
            throw new RuntimeException('EUMETSAT endpoint tile dimensions do not match.');
        }

        $output = imagecreatetruecolor($width, $height);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        $transparent = imagecolorallocatealpha($output, 0, 0, 0, 127);
        imagefill($output, 0, 0, $transparent);
        $inverse = 1.0 - $fraction;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                // Move the earlier observation forward and the later
                // observation backward to their shared intermediate position.
                $sourceAx = (int)round($x - ($motionX * $fraction));
                $sourceAy = (int)round($y - ($motionY * $fraction));
                $sourceBx = (int)round($x + ($motionX * (1.0 - $fraction)));
                $sourceBy = (int)round($y + ($motionY * (1.0 - $fraction)));
                $a = ($sourceAx >= 0 && $sourceAx < $width && $sourceAy >= 0 && $sourceAy < $height)
                    ? imagecolorsforindex($first, imagecolorat($first, $sourceAx, $sourceAy))
                    : ['red' => 0, 'green' => 0, 'blue' => 0, 'alpha' => 127];
                $b = ($sourceBx >= 0 && $sourceBx < $width && $sourceBy >= 0 && $sourceBy < $height)
                    ? imagecolorsforindex($second, imagecolorat($second, $sourceBx, $sourceBy))
                    : ['red' => 0, 'green' => 0, 'blue' => 0, 'alpha' => 127];
                $alphaA = (127 - (int)$a['alpha']) / 127.0;
                $alphaB = (127 - (int)$b['alpha']) / 127.0;
                $weightedA = $alphaA * $inverse;
                $weightedB = $alphaB * $fraction;
                $alpha = $weightedA + $weightedB;
                if ($alpha <= 0.00001) continue;

                // Blend premultiplied colour so transparent cloud/rain pixels
                // do not create dark halos around partially transparent edges.
                $red = (int)round(((int)$a['red'] * $weightedA + (int)$b['red'] * $weightedB) / $alpha);
                $green = (int)round(((int)$a['green'] * $weightedA + (int)$b['green'] * $weightedB) / $alpha);
                $blue = (int)round(((int)$a['blue'] * $weightedA + (int)$b['blue'] * $weightedB) / $alpha);
                $gdAlpha = 127 - (int)round(max(0.0, min(1.0, $alpha)) * 127);
                $colour = imagecolorallocatealpha(
                    $output,
                    max(0, min(255, $red)),
                    max(0, min(255, $green)),
                    max(0, min(255, $blue)),
                    max(0, min(127, $gdAlpha))
                );
                imagesetpixel($output, $x, $y, $colour);
            }
        }

        ob_start();
        $ok = imagepng($output);
        $png = ob_get_clean();
        imagedestroy($first);
        imagedestroy($second);
        imagedestroy($output);
        if (!$ok || !is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException('Could not encode an interpolated EUMETSAT PNG.');
        }
        return $png;
    }
}
