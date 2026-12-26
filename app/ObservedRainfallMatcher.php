<?php
declare(strict_types=1);

/**
 * Match independently timed satellite rainfall imagery to cloud frames.
 *
 * A rainfall observation can be used at most once. The closest timestamp is
 * selected in either direction, but only within the configured tolerance.
 */
final class ObservedRainfallMatcher
{
    /**
     * @param list<int> $cloudEpochs Cloud-frame UTC Unix timestamps in display order.
     * @param list<int> $rainEpochs Rainfall WMS UTC Unix timestamps.
     * @return array<int, array{timestamp:int, ageSeconds:int}>
     */
    public static function match(array $cloudEpochs, array $rainEpochs, int $toleranceSeconds = 3600): array
    {
        if ($toleranceSeconds < 0 || $toleranceSeconds > 6 * 3600) {
            throw new InvalidArgumentException('Rainfall matching tolerance must be between zero and six hours.');
        }
        foreach ([$cloudEpochs, $rainEpochs] as $epochs) {
            foreach ($epochs as $epoch) {
                if (!is_int($epoch) || $epoch < 0) {
                    throw new InvalidArgumentException('Rainfall matching timestamps must be non-negative UTC Unix integers.');
                }
            }
        }

        $availableRain = array_values(array_unique($rainEpochs));
        rsort($availableRain, SORT_NUMERIC);
        $used = [];
        $matches = [];

        foreach ($cloudEpochs as $cloudEpoch) {
            $bestRain = null;
            $bestAge = PHP_INT_MAX;
            foreach ($availableRain as $rainEpoch) {
                if (isset($used[$rainEpoch])) continue;
                $age = abs($rainEpoch - $cloudEpoch);
                if ($age > $toleranceSeconds) continue;
                if ($age < $bestAge || ($age === $bestAge && ($bestRain === null || $rainEpoch > $bestRain))) {
                    $bestRain = $rainEpoch;
                    $bestAge = $age;
                }
            }
            if ($bestRain === null) continue;
            $used[$bestRain] = true;
            $matches[$cloudEpoch] = [
                'timestamp' => $bestRain,
                'ageSeconds' => $bestAge,
            ];
        }

        return $matches;
    }
}
