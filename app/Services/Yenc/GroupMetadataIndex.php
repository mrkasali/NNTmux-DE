<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use PDO;
use RuntimeException;

/** One private SQLite file per group. No article bodies, subjects, posters or cleartext names. */
final class GroupMetadataIndex
{
    public function __construct(private PDO $db, private YencService $decoder)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE IF NOT EXISTS segments (
            mid TEXT PRIMARY KEY, num INTEGER, counterless INTEGER, identity TEXT,
            size INTEGER, slot INTEGER, total INTEGER, lo INTEGER, hi INTEGER, piece TEXT, whole TEXT
        );
        CREATE INDEX IF NOT EXISTS file_position ON segments(identity,slot);
        CREATE TABLE IF NOT EXISTS progress (id INTEGER PRIMARY KEY, next_num INTEGER);
        CREATE TEMP TABLE IF NOT EXISTS pending (mid TEXT, binary_id INTEGER, slot INTEGER, total INTEGER);
        CREATE INDEX IF NOT EXISTS temp.pending_id ON pending(mid);
        CREATE INDEX IF NOT EXISTS temp.pending_owner ON pending(binary_id)');
    }

    public function cursor(int $last): int
    {
        $next = $this->db->query('SELECT next_num FROM progress WHERE id=1')->fetchColumn();

        return $next === false ? $last : (int) $next;
    }

    public function checkpoint(int $next): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO progress VALUES(1,?)')->execute([$next]);
    }

    public function known(string $id): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM segments WHERE mid=?');
        $q->execute([hash('sha256', $id)]);

        return (bool) $q->fetchColumn();
    }

    /** @param iterable<object> $parts Current pending rows, not a persistent association. */
    public function pending(iterable $parts): void
    {
        $this->db->exec('DELETE FROM pending');
        $q = $this->db->prepare('INSERT INTO pending VALUES(?,?,?,?)');
        foreach ($parts as $row) {
            $q->execute([hash('sha256', trim($row->messageid, '<> ')), $row->binaries_id, $row->partnumber, $row->totalparts]);
        }
    }

    public function record(string $id, int $number, bool $counterless, string $body): string
    {
        if ($this->known($id)) {
            return 'cached';
        }
        $entry = $this->metadata($body);
        $this->db->prepare('INSERT INTO segments VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $id), $number, (int) $counterless, ...($entry ?? array_fill(0, 8, null))]);

        return $entry === null ? 'unusable' : 'valid';
    }

    /** @return list<int|string>|null */
    private function metadata(string $body): ?array
    {
        $f = ArticleFrame::parse($body);
        if (! $f?->part || ! isset($f->header['total']) || trim($f->header['name']) === ''
            || strlen($f->header['name']) > 512 || preg_match('~[\x00-\x1f/\\\\]~', $f->header['name'])
            || preg_match_all('/^=ybegin[ \t]/im', $body) !== 1 || preg_match_all('/^=yend[ \t]/im', $body) !== 1) {
            return null;
        }
        try {
            $data = $this->decoder->decode($body);
        } catch (RuntimeException) {
            return null;
        }
        $slot = (int) $f->header['part'];
        $total = (int) $f->header['total'];
        $size = (int) $f->header['size'];
        $lo = (int) $f->part['begin'];
        $hi = (int) $f->part['end'];
        $whole = strtolower($f->trailer['crc32'] ?? '');
        if (! is_string($data) || $total < 2 || ($slot === 1) !== ($lo === 1)
            || ($slot === $total) !== ($hi === $size) || ($whole !== '' && ! preg_match('/^[a-f0-9]{8}$/D', $whole))) {
            return null;
        }

        return [hash('sha256', $f->header['name']."\0".$size), $size, $slot, $total, $lo, $hi,
            hash('crc32b', $data), $whole];
    }

    /** Combine independently validated CRC32B values in byte order (zlib convention). */
    private static function appendCrc(int $crc, int $piece, int $length): int
    {
        static $powers = [];
        if (! $powers) {
            $matrix = [0xedb88320];
            for ($i = 1; $i < 32; $i++) {
                $matrix[] = 1 << ($i - 1);
            }
            // Square the one-bit shift operator to obtain powers of the byte shift.
            for ($i = 0; $i < 34; $i++) {
                $matrix = array_map(static fn ($v) => self::applyShift($matrix, $v), $matrix);
                if ($i >= 2) {
                    $powers[] = $matrix;
                }
            }
        }
        for ($i = 0; $length; $length >>= 1, $i++) {
            if ($length & 1) {
                $crc = self::applyShift($powers[$i], $crc);
            }
        }

        return $crc ^ $piece;
    }

    /** @param list<int> $matrix */
    private static function applyShift(array $matrix, int $value): int
    {
        $result = 0;
        for ($i = 0; $value; $value >>= 1, $i++) {
            if ($value & 1) {
                $result ^= $matrix[$i];
            }
        }

        return $result;
    }

    /** @return array<string,int> */
    public function report(): array
    {
        $stats = ['cached_articles' => (int) $this->db->query('SELECT COUNT(*) FROM segments')->fetchColumn(),
            'valid_parts' => 0, 'pending_parts' => 0, 'counterless_parts' => 0, 'conflicts' => 0,
            'pending_inconclusive' => 0, 'partial' => 0, 'coverage_only' => 0, 'verified_files' => 0, 'adjacent_hints' => 0,
            'verified_pending_files' => 0, 'verified_counterless_slots' => 0];
        $rows = $this->db->query('SELECT s.*,p.binary_id,p.slot AS stored_slot,p.total AS stored_total,
            (SELECT COUNT(*) FROM pending q WHERE q.binary_id=p.binary_id) AS owner_parts
            FROM segments s LEFT JOIN pending p ON p.mid=s.mid
            WHERE s.identity IS NOT NULL ORDER BY s.identity,s.slot');
        $file = null;
        $finish = static function () use (&$file, &$stats): void {
            if (! $file) {
                return;
            }
            $complete = $file['count'] === $file['total'];
            if ($file['bad'] || ($complete && $file['whole'] !== '' && sprintf('%08x', $file['crc']) !== $file['whole'])) {
                $stats['conflicts']++;
                return;
            }
            $stats['adjacent_hints'] += $file['hints'];
            if (! $complete) {
                $stats['partial']++;
            } elseif ($file['whole'] === '') {
                $stats['coverage_only']++;
            } else {
                $stats['verified_files']++;
                if ($file['owner'] !== null && $file['stored'] !== $file['expected']) {
                    // Some local slots have no verified match yet, or refer to another file.
                    $stats['pending_inconclusive']++;
                } elseif ($file['owner'] !== null && $file['missing'] > 0) {
                    $stats['verified_pending_files']++;
                    $stats['verified_counterless_slots'] += $file['missing'];
                }
            }
        };
        while ($r = $rows->fetch(PDO::FETCH_OBJ)) {
            if (($file['id'] ?? null) !== $r->identity) {
                $finish();
                $file = ['id' => $r->identity, 'total' => $r->total, 'count' => 0, 'bad' => false,
                    'last' => 0, 'end' => 0, 'crc' => 0, 'whole' => '', 'owner' => null,
                    'stored' => 0, 'expected' => 0, 'missing' => 0, 'hints' => 0, 'previous' => ''];
            }
            $stats['valid_parts']++;
            $file['count']++;
            $type = '';
            if ($r->binary_id !== null) {
                $stats['pending_parts']++;
                $file['stored']++;
                $file['expected'] = $r->owner_parts;
                $file['owner'] ??= $r->binary_id;
                $file['bad'] |= $file['owner'] !== $r->binary_id || $r->stored_slot !== $r->slot || $r->stored_total !== $r->total;
                $type = 'stored';
            } elseif ($r->counterless) {
                $stats['counterless_parts']++;
                $file['missing']++;
                $type = 'candidate';
            }
            $adjacent = $r->slot === $file['last'] + 1;
            $file['bad'] |= $r->slot <= $file['last'] || $r->total !== $file['total']
                || $r->lo <= $file['end'] || ($adjacent && $r->lo !== $file['end'] + 1);
            if ($adjacent && $type && $file['previous'] && $type !== $file['previous']) {
                $file['hints']++;
            }
            if ($r->whole !== '') {
                $file['bad'] |= $file['whole'] !== '' && $file['whole'] !== $r->whole;
                $file['whole'] = $r->whole;
            }
            $file['crc'] = self::appendCrc($file['crc'], hexdec($r->piece), $r->hi - $r->lo + 1);
            $file['last'] = $r->slot;
            $file['end'] = $r->hi;
            $file['previous'] = $type;
        }
        $finish();

        return $stats;
    }
}
