<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use Illuminate\Support\Facades\Redis;

final class TotalConflict
{
    /** A conflicting file gets its own collection, never a second file in the
     * original numbered slot. Accept only a consistent fixed-width layout. */
    public static function isolationKey(array $header, int $group, int $stored, string $raw, \App\Services\YencService $decoder): ?string
    {
        $frame = ArticleFrame::parse($raw);
        $slot = (int) $header['matches'][2];
        $total = (int) $header['matches'][3];
        $poster = trim((string) ($header['From'] ?? ''));
        if ($stored < 1 || $total === $stored || $slot < 1 || $total < 2 || $poster === ''
            || self::classify($frame, $slot, $total, $stored) !== 'matches_header'
            || trim($frame->header['name']) === '') {
            return null;
        }
        try {
            $data = $decoder->decode($raw);
        } catch (\RuntimeException) {
            return null;
        }
        if (!is_string($data) || $data === '') {
            return null;
        }
        $size = (int) $frame->header['size'];
        $offset = (int) $frame->part['begin'] - 1;
        $width = $slot === $total ? intdiv($offset, $slot - 1) : strlen($data);
        if ($width < 1 || $offset !== ($slot - 1) * $width || intdiv($size - 1, $width) + 1 !== $total
            || (int) $frame->part['end'] !== min($size, $slot * $width)) {
            return null;
        }

        return hash('sha256', serialize([$group, $poster, $header['matches'][1], $frame->header['name'], $size, $width, $total]));
    }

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
