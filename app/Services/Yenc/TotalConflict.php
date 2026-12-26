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
        return self::assess($header, $group, $stored, $raw, $decoder, false)[0];
    }

    /** Return a stable diagnostic code, never payload, filename or exception text.
     * Only the TV journal can derive a missing total from independently checked geometry. */
    public static function assess(array $header, int $group, int $stored, string $raw,
        \App\Services\YencService $decoder, bool $infer): array
    {
        $slot = (int) $header['matches'][2];
        $total = (int) $header['matches'][3];
        $poster = trim((string) ($header['From'] ?? ''));
        if ($stored < 1 || $total === $stored || $slot < 1 || $slot > $total || $total < 2 || $poster === '') {
            return [null, 'y_header'];
        }
        $frame = ArticleFrame::parse($raw);
        if (!$frame || trim($frame->header['name']) === '') {
            return [null, 'y_frame'];
        }
        if (!$frame->part) {
            return [null, 'y_no_range'];
        }
        $head = $frame->header;
        $tail = $frame->trailer;
        if (!isset($head['part'], $tail['part'])) {
            return [null, 'y_no_slot'];
        }
        $missing = !isset($head['total']);
        $classification = self::classify($frame, $slot, $total, $stored);
        if ($classification !== 'matches_header') {
            $reason = match ($classification) {
                'invalid_range' => 'y_range',
                'different_slot' => 'y_slot',
                'matches_database' => 'y_db_total',
                'different_total' => 'y_other_total',
                default => $missing ? 'y_no_total' : 'y_bad_total',
            };
            if (!$infer || $reason !== 'y_no_total' || isset($tail['total'])) {
                return [null, $reason];
            }
        }
        if (isset($tail['total']) && (int) $tail['total'] !== $total) {
            return [null, 'y_tail_total'];
        }
        if (!isset($tail['pcrc32'])) {
            return [null, 'y_no_crc'];
        }
        try {
            $data = $decoder->decode($raw);
        } catch (\RuntimeException $error) {
            return [null, match (true) {
                str_starts_with($error->getMessage(), 'CRC32') => 'y_crc',
                str_starts_with($error->getMessage(), 'Declared and decoded') => 'y_length',
                str_starts_with($error->getMessage(), 'Unmatched') => 'y_escape',
                default => 'y_decode',
            }];
        }
        if (!is_string($data) || $data === '') {
            return [null, 'y_empty'];
        }
        $size = (int) $head['size'];
        $offset = (int) $frame->part['begin'] - 1;
        $width = $slot === $total ? intdiv($offset, $slot - 1) : strlen($data);
        if ($width < 1 || $offset !== ($slot - 1) * $width) {
            return [null, 'y_offset'];
        }
        if (intdiv($size - 1, $width) + 1 !== $total) {
            return [null, 'y_size_total'];
        }
        if ((int) $frame->part['end'] !== min($size, $slot * $width)) {
            return [null, 'y_end'];
        }
        $key = hash('sha256', serialize([$group, $poster, $header['matches'][1], $head['name'], $size, $width, $total]));
        return [$key, $missing ? 'y_derived' : 'y_exact'];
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
