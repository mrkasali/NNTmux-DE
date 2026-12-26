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

    /** Round-robin across missing slots. Use proximity to the nearest verified
     * upload sequence and plausible wire size only to rank, never to accept. */
    public static function candidates(\PDO $db, int $fileSize): array
    {
        $sql = <<<'SQL'
WITH positions AS (
    SELECT num,mid,bytes,slot,attempts,status,num-slot AS base,
           CASE WHEN status IN ('anchor','match') THEN num-slot END AS verified
    FROM jobs WHERE status IN ('pending','anchor','match')
), neighbours AS (
    SELECT *,max(verified IS NOT NULL) OVER (PARTITION BY slot) AS covered,
           max(verified) OVER (ORDER BY base RANGE BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS prev,
           min(verified) OVER (ORDER BY base RANGE BETWEEN CURRENT ROW AND UNBOUNDED FOLLOWING) AS following_base
    FROM positions
), ranked AS (
    SELECT num,mid,bytes,slot,attempts,covered,
           min(coalesce(base-prev,2147483647),coalesce(following_base-base,2147483647)) AS distance,
           CASE WHEN slot=261 THEN bytes>1.10*:average
                ELSE bytes<0.95*:average OR bytes>1.10*:average END AS unlikely
    FROM neighbours WHERE status='pending'
), rounds AS (
    SELECT *,row_number() OVER (PARTITION BY slot ORDER BY attempts,unlikely,distance,num) AS turn
    FROM ranked
)
SELECT * FROM rounds ORDER BY attempts,covered,turn,unlikely,distance,num LIMIT 200
SQL;
        $query = $db->prepare($sql);
        $query->execute(['average' => $fileSize / self::TOTAL]);

        return $query->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Reserve all reads in the parent, including failed reads and framing.
     * A smaller trailing segment may still fit after a larger one is deferred. */
    public function batches(array $jobs, int $width): iterable
    {
        $batch = [];
        foreach ($jobs as $job) {
            $limit = $this->reserve((int) $job['bytes']);
            if ($limit <= 0) {
                continue;
            }
            $batch[] = json_encode([$job['mid'], (int) $job['slot'], $limit, (int) $job['num']], JSON_THROW_ON_ERROR);
            if (count($batch) === $width) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch) {
            yield $batch;
        }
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
