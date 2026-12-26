<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use RuntimeException;

/** File-level evidence only. No raw article data survives a probe. */
final class FamilyProof
{
    public const BUDGET = 67108864;
    public const TOTAL = 261;
    private int $reserved = 0;

    public function reserve(int $bytes): int
    {
        if ($bytes < 1 || $bytes > 2097152) {
            return -1;
        }
        $limit = $bytes + 8192;
        if ($this->reserved + $limit > self::BUDGET) {
            return 0;
        }
        $this->reserved += $limit;

        return $limit;
    }

    public function used(): int
    {
        return $this->reserved;
    }

    public static function evidence(string $raw, int $slot, YencService $decoder): array
    {
        $frame = ArticleFrame::parse($raw);
        if (!$frame || !$frame->part || trim($frame->header['name']) === ''
            || (int) ($frame->header['total'] ?? 0) !== self::TOTAL
            || (int) ($frame->header['part'] ?? 0) !== $slot || $slot < 1 || $slot > self::TOTAL) {
            throw new RuntimeException('frame');
        }
        // The strict decoder checks part CRC, decoded length, trailer slot and range.
        $data = $decoder->decode($raw);
        if (!is_string($data) || $data === '') {
            throw new RuntimeException('decode');
        }
        $whole = $frame->trailer['crc32'] ?? null;
        if ($whole !== null && !preg_match('/\A[0-9a-f]{1,8}\z/i', $whole)) {
            throw new RuntimeException('file checksum');
        }

        return ['identity'=>hash('sha256', $frame->header['name']), 'size'=>(int) $frame->header['size'],
            'slot'=>$slot, 'begin'=>(int) $frame->part['begin'], 'end'=>(int) $frame->part['end'],
            'crc'=>hash('crc32b', $data), 'whole'=>$whole === null ? null : str_pad(strtolower($whole), 8, '0', STR_PAD_LEFT)];
    }

    /** Advance the standard reflected CRC-32 by n bytes, then combine the next
     * verified part. This lets us verify the trailer without caching media. */
    private static function append(int $crc, int $next, int $n): int
    {
        static $powers = [];
        if (!$powers) {
            for ($i = 0; $i < 32; $i++) {
                $v = 1 << $i;
                for ($b = 0; $b < 8; $b++) {
                    $v = ($v >> 1) ^ (($v & 1) ? 0xedb88320 : 0);
                }
                $powers[0][] = $v;
            }
        }
        for ($i = 0; $n > 0; $i++, $n >>= 1) {
            if (!isset($powers[$i])) {
                $prev = $powers[$i - 1];
                $powers[$i] = array_map(static fn ($v) => self::apply($prev, $v), $prev);
            }
            if ($n & 1) {
                $crc = self::apply($powers[$i], $crc);
            }
        }

        return $crc ^ $next;
    }

    private static function apply(array $matrix, int $v): int
    {
        $result = 0;
        for ($i = 0; $v; $i++, $v >>= 1) {
            if ($v & 1) {
                $result ^= $matrix[$i];
            }
        }

        return $result;
    }

    /** Require one candidate per slot, including the original local article. */
    public static function verify(array $rows, int $anchor, string $mid): array
    {
        if (PHP_INT_SIZE < 8 || count($rows) !== self::TOTAL) {
            throw new RuntimeException('incomplete or ambiguous');
        }
        $slots = $ids = $numbers = $whole = [];
        $first = reset($rows);
        foreach ($rows as $row) {
            $id = trim($row['mid'], '<> ');
            if (isset($slots[$row['slot']]) || isset($ids[$id]) || isset($numbers[$row['num']])
                || $id === '' || $row['identity'] !== $first['identity'] || $row['size'] !== $first['size']
                || !preg_match('/\A[0-9a-f]{8}\z/', $row['crc'])) {
                throw new RuntimeException('ambiguous');
            }
            $slots[$row['slot']] = $row;
            $ids[$id] = $numbers[$row['num']] = true;
            if ($row['whole'] !== null) {
                $whole[$row['whole']] = true;
            }
        }
        ksort($slots);
        if (array_keys($slots) !== range(1, self::TOTAL) || $slots[$anchor]['mid'] !== $mid
            || count($whole) !== 1 || $slots[self::TOTAL]['whole'] === null) {
            throw new RuntimeException('anchor, coverage or checksum missing');
        }
        $offset = $crc = 0;
        foreach ($slots as $row) {
            if ($row['begin'] !== $offset + 1 || $row['end'] < $row['begin']) {
                throw new RuntimeException('non-contiguous range');
            }
            $crc = self::append($crc, (int) hexdec($row['crc']), $row['end'] - $offset);
            $offset = $row['end'];
        }
        if ($offset !== $first['size'] || sprintf('%08x', $crc) !== $slots[self::TOTAL]['whole']) {
            throw new RuntimeException('file CRC or size mismatch');
        }

        return $slots;
    }
}
