<?php
declare(strict_types=1);

/**
 * Selects a rolling, approximately-hourly cloud animation and marks rainfall
 * only when an H60B observation exists at the identical UTC timestamp.
 *
 * The sequence anchor is not tied to :00, :15, :30 or :45. Any genuine cloud
 * timestamp may anchor the rolling hour pattern. Missing exact rain matches
 * remain cloud-only frames; they are never filled with nearby observations.
 */
final class ObservedFrameTimeline
{
    /**
     * @param string[] $cloudTimes Genuine, prepared cloud timestamps in UTC.
     * @param string[] $rainTimes Genuine H60B timestamps in UTC.
     * @return array<int, array{time:string, precipitationAvailable:bool}>
     */
    public static function select(
        array $cloudTimes,
        array $rainTimes,
        int $frameLimit = 4,
        int $intervalSeconds = 3600
    ): array {
        if ($frameLimit < 1 || $frameLimit > 4) {
            throw new InvalidArgumentException('Observed animation frame limit must be between 1 and 4.');
        }
        if ($intervalSeconds !== 3600) {
            throw new InvalidArgumentException('Observed cloud animation targets one-hour intervals.');
        }

        $cloudEpochs = self::timestampSet($cloudTimes);
        if ($cloudEpochs === []) {
            return [];
        }
        $rainEpochs = self::timestampSet($rainTimes);

        // Try every real cloud timestamp as the newest frame of a sequence.
        // A sequence stops at the first missing hourly cloud observation: it
        // must not skip a slot or manufacture an intermediate frame.
        $anchors = array_keys($cloudEpochs);
        rsort($anchors, SORT_NUMERIC);
        $best = [];
        $bestPairs = -1;
        $bestAnchor = PHP_INT_MIN;

        foreach ($anchors as $anchor) {
            $candidate = [];
            $pairedCount = 0;
            for ($slot = 0; $slot < $frameLimit; $slot++) {
                $epoch = $anchor - ($slot * $intervalSeconds);
                if (!isset($cloudEpochs[$epoch])) {
                    break;
                }
                $paired = isset($rainEpochs[$epoch]);
                if ($paired) {
                    $pairedCount++;
                }
                $candidate[] = [
                    'time' => $cloudEpochs[$epoch],
                    'precipitationAvailable' => $paired,
                ];
            }

            // Exact paired frames take priority. If tied, prefer the sequence
            // that fills more hourly slots, then the most recent anchor.
            if ($pairedCount > $bestPairs ||
                ($pairedCount === $bestPairs && count($candidate) > count($best)) ||
                ($pairedCount === $bestPairs && count($candidate) === count($best) && $anchor > $bestAnchor)) {
                $best = $candidate;
                $bestPairs = $pairedCount;
                $bestAnchor = $anchor;
            }
        }

        return $best;
    }

    /**
     * @param string[] $times
     * @return array<int, string> Epoch => canonical UTC timestamp.
     */
    private static function timestampSet(array $times): array
    {
        $set = [];
        foreach ($times as $time) {
            if (!is_string($time)) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat(
                '!Y-m-d\\TH:i:s\\Z',
                $time,
                new DateTimeZone('UTC')
            );
            if (!$date || $date->format('Y-m-d\\TH:i:s\\Z') !== $time) {
                continue;
            }
            $set[$date->getTimestamp()] = $time;
        }
        return $set;
    }
}
