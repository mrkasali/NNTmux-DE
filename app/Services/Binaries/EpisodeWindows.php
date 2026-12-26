<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use Illuminate\Support\Facades\Cache;

final class EpisodeWindows
{
    public const EDGES = [0, 7, 30, 60, 90];
    public const PROBES = 24;
    public const SAMPLE = 16;

    /** Redis can return plain decimal strings even when the writer stored an int. */
    public static function number(mixed $value): int
    {
        if (is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 1) {
            throw new \UnexpectedValueException('Invalid cached episode boundary');
        }

        return $value;
    }

    public static function epoch(string $root): int
    {
        return self::number(Cache::remember($root.':epoch', 90 * 86400, static fn () => time()));
    }

    public static function window(int $slot, int $minute): array
    {
        $i = ($slot + $minute) % (count(self::EDGES) - 1);

        return [self::EDGES[$i], self::EDGES[$i + 1]];
    }

    /** Only header samples. A sparse or interrupted response cannot advance a scan cursor. */
    public static function locate(int $first, int $last, int $target, array &$state, callable $fetch): ?int
    {
        $low = max($first, self::number($state['low'] ?? $first));
        $high = self::number($state['high'] ?? $last);
        if ($high > $last || $low > $high) {
            throw new \RuntimeException('Article range changed');
        }
        for ($i = 0; $i < self::PROBES && $high - $low > 1000; $i++) {
            $mid = $low + intdiv($high - $low, 2);
            $miss = $state['miss'] ?? 0;
            $shift = $miss === 0 ? 0 : ($miss % 2 ? -1 : 1)
                * min(intdiv($high - $low, 3), 64 << min(24, intdiv($miss - 1, 2)));
            $from = $mid + $shift;
            $to = $from + self::SAMPLE - 1;
            $rows = $fetch($from, $to);
            if ($rows === null) {
                return null;
            }
            $dates = [];
            foreach ($rows as $row) {
                $number = (int) ($row['Number'] ?? 0);
                $date = WantedHistory::timestamp($row['Date'] ?? null);
                if ($number >= $from && $number <= $to && $date > 0 && $date <= time() + 300) {
                    $dates[$number] = $date;
                }
            }
            if (! $dates) {
                $state['miss'] = ($state['miss'] ?? 0) + 1;

                return null;
            }
            sort($dates, SORT_NUMERIC);
            if ($dates[intdiv(count($dates), 2)] < $target) {
                $low = $from;
            } else {
                $high = $to;
            }
            $state = compact('low', 'high');
        }

        return $high - $low <= 1000 ? $high : null;
    }

    /** Both neighbours use the same article boundary despite noisy dates. */
    public static function bounds(string $root, int $epoch, array $window, int $first, int $last, callable $fetch): ?array
    {
        [$from, $to] = $window;
        if ($from > 0) {
            $key = $root.':split:'.$from;
            $split = Cache::get($key);
            if ($split === null) {
                $state = Cache::get($key.':bracket', []);
                try {
                    $split = self::locate($first, $last, $epoch - $from * 86400, $state, $fetch);
                } finally {
                    Cache::put($key.':bracket', $state, 86400);
                }
                if ($split === null) {
                    return null;
                }
                if (! Cache::put($key, $split, 90 * 86400)) {
                    throw new \RuntimeException('Cannot persist episode boundary');
                }
            }
            $split = self::number($split);
            if ($split > $last) {
                throw new \RuntimeException('Group numbering changed');
            }
            $last = $split;
        }
        if ($to < 90) {
            $lower = Cache::get($root.':split:'.$to);
            if ($lower !== null) {
                $first = max($first, self::number($lower) + 1);
            }
        }

        return [$first, $last];
    }
}
