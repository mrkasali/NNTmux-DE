<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use Illuminate\Support\Facades\Redis;

final class TotalConflict
{
    // Per group: numeric article and binary IDs, stored total, slot, incoming total.
    // No subjects, filenames, bodies, message IDs or poster identities.
    public static function remember(int $group, array $rows, bool $repair): array
    {
        if (!$rows) {
            return [];
        }
        try {
            $redis = Redis::connection();
            $key = 'de:totals:v1:'.$group;
            $previous = $repair ? $redis->lrange($key, 0, 255) : [];
            $encoded = array_map(static fn ($row) => implode(':', $row), $rows);
            $redis->pipeline(static function ($pipe) use ($key, $encoded) {
                $pipe->lpush($key, ...array_values($encoded));
                $pipe->ltrim($key, 0, 255);
                $pipe->expire($key, 86400);
            });

            return array_keys(array_intersect($encoded, $previous));
        } catch (\Throwable) {
            return []; // Keep normal retries if evidence cannot be confirmed.
        }
    }

    public static function classify(?ArticleFrame $frame, int $slot, int $incoming, int $stored): string
    {
        if (!$frame || !$frame->part) {
            return 'missing_frame';
        }
        $head = $frame->header;
        $start = (int) ($frame->part['begin'] ?? 0);
        $end = (int) ($frame->part['end'] ?? 0);
        if ($start < 1 || $end < $start || $end > (int) $head['size']
            || $end - $start + 1 !== (int) ($frame->trailer['size'] ?? 0)) {
            return 'invalid_range';
        }
        if ((int) ($head['part'] ?? 0) !== $slot || (int) ($frame->trailer['part'] ?? $slot) !== $slot) {
            return 'different_slot';
        }
        $total = $head['total'] ?? '';
        if (!ctype_digit($total) || (int) $total < $slot) {
            return 'unknown_total';
        }

        return match ((int) $total) {
            $incoming => 'matches_header',
            $stored => 'matches_database',
            default => 'different_total',
        };
    }
}
