<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use PDO;
use RuntimeException;

/** One private SQLite file per group. No article bodies, subjects, posters or cleartext names. */
final class GroupMetadataIndex
{
    private array $verifiedSingle = [];

    public function verifiedSingle(): array
    {
        return $this->verifiedSingle;
    }

    public function __construct(private PDO $db, private YencService $decoder)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE IF NOT EXISTS segments (
            mid TEXT PRIMARY KEY, num INTEGER, counterless INTEGER, identity TEXT,
            size INTEGER, slot INTEGER, total INTEGER, lo INTEGER, hi INTEGER, piece TEXT, whole TEXT
        );
        CREATE INDEX IF NOT EXISTS file_position ON segments(identity,slot);
        CREATE TABLE IF NOT EXISTS progress (id INTEGER PRIMARY KEY, next_num INTEGER);
        CREATE TABLE IF NOT EXISTS daily (day TEXT PRIMARY KEY, used INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS parity_files (identity TEXT PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS names (identity TEXT PRIMARY KEY, digest TEXT NOT NULL);
        CREATE INDEX IF NOT EXISTS name_digest ON names(digest);
        CREATE TEMP TABLE IF NOT EXISTS pending (mid TEXT, binary_id INTEGER, slot INTEGER, total INTEGER, num INTEGER, reported INTEGER);
        CREATE INDEX IF NOT EXISTS temp.pending_id ON pending(mid);
        CREATE INDEX IF NOT EXISTS temp.pending_owner ON pending(binary_id)');
    }

    public function usedToday(): int
    {
        return (int) $this->db->query("SELECT used FROM daily WHERE day=date('now')")->fetchColumn();
    }

    /** Single writer under the index lock. Reserve before dispatch, including failed attempts. */
    public function charge(int $bytes): void
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('Positive charge required');
        }
        $this->db->prepare("INSERT INTO daily VALUES(date('now'),?)
            ON CONFLICT(day) DO UPDATE SET used=used+excluded.used")->execute([$bytes]);
    }

    /** Priority is only a search hint. A subject never establishes ownership. */
    public function priority(string $id, string $subject): int
    {
        $q = $this->db->prepare('SELECT 1 FROM pending WHERE mid=?');
        $q->execute([hash('sha256', $id)]);
        if ($q->fetchColumn()) {
            return 2;
        }
        if (preg_match('/"([^"]{1,512})"/', $subject, $m)) {
            $q = $this->db->prepare('SELECT 1 FROM names n JOIN segments s ON s.identity=n.identity
                JOIN pending p ON p.mid=s.mid WHERE n.digest=? LIMIT 1');
            $q->execute([hash('sha256', $m[1])]);
            if ($q->fetchColumn()) {
                return 3;
            }
        }

        return 0;
    }

    /** Exclude only the current pending members of files with verified PAR2 metadata. */
    public function parityMembers(): array
    {
        return $this->db->query('SELECT p.mid FROM pending p JOIN
            (SELECT DISTINCT q.binary_id FROM pending q JOIN segments s ON s.mid=q.mid
            JOIN parity_files f ON f.identity=s.identity WHERE q.slot=s.slot AND q.total=s.total) a
            ON a.binary_id=p.binary_id')->fetchAll(PDO::FETCH_COLUMN);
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
        $q = $this->db->prepare('INSERT INTO pending VALUES(?,?,?,?,?,?)');
        foreach ($parts as $row) {
            $q->execute([hash('sha256', trim($row->messageid, '<> ')), $row->binaries_id, $row->partnumber, $row->totalparts, $row->number ?? null, $row->currentparts ?? null]);
        }
    }

    public function matchingSlot(string $anchor, string $other, int $slot, int $total): ?int
    {
        $q = $this->db->prepare('SELECT CASE WHEN a.identity=b.identity AND b.total=a.total THEN b.slot ELSE 0 END
            FROM segments a CROSS JOIN segments b
            WHERE a.mid=? AND b.mid=? AND a.slot=? AND a.total=? AND b.identity IS NOT NULL AND a.identity IS NOT NULL');
        $q->execute([hash('sha256', $anchor), hash('sha256', $other), $slot, $total]);

        $value = $q->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    public function distribution(): array
    {
        return $this->db->query('SELECT COUNT(*) AS files, COUNT(CASE WHEN slots=1 THEN 1 END) AS single_slot,
            COUNT(CASE WHEN slots+1=total THEN 1 END) AS one_missing,
            COUNT(CASE WHEN slots<>reported THEN 1 END) AS count_mismatch,
            COUNT(CASE WHEN slots<>records THEN 1 END) AS duplicate_slots,
            COUNT(CASE WHEN first_slot<1 OR last_slot>total THEN 1 END) AS invalid_slots,
            COUNT(CASE WHEN slots>1 AND span>total*10 THEN 1 END) AS spread_over_10x,
            COUNT(CASE WHEN slots=total THEN 1 END) AS already_full
            FROM (SELECT binary_id,total,reported,COUNT(*) records,COUNT(DISTINCT slot) slots,
                MIN(slot) first_slot,MAX(slot) last_slot,MAX(num)-MIN(num) span FROM pending GROUP BY binary_id)')
            ->fetch(PDO::FETCH_ASSOC);
    }

    /** Rotate through pending files independently of the sequential group cursor. */
    public function anchors(int $first, int $last): array
    {
        $q = $this->db->prepare('SELECT binary_id,MIN(num) AS num FROM pending
            WHERE num BETWEEN ? AND ? GROUP BY binary_id
            ORDER BY binary_id <= COALESCE((SELECT next_num FROM progress WHERE id=2),0), binary_id LIMIT 32');
        $q->execute([$first, $last]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function replayAnchors(int $first, int $last): array
    {
        $this->db->exec('INSERT OR IGNORE INTO progress SELECT 3,next_num FROM progress WHERE id=2');
        $q = $this->db->prepare('SELECT binary_id,MIN(num) AS num FROM pending
            WHERE num BETWEEN ? AND ? AND binary_id <= COALESCE((SELECT next_num FROM progress WHERE id=3),0)
            GROUP BY binary_id ORDER BY binary_id DESC LIMIT 64');
        $q->execute([$first, $last]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Choose stored neighbours on both sides of the only missing position. */
    public function almostComplete(int $first, int $last): array
    {
        $owners = $this->db->query('SELECT binary_id,total FROM pending GROUP BY binary_id
            HAVING COUNT(*)=total-1 AND COUNT(DISTINCT slot)=COUNT(*) AND MIN(slot)>0 AND MAX(slot)<=total
            ORDER BY total,binary_id LIMIT 32');
        $rows = [];
        foreach ($owners as $file) {
            $slots = array_column($this->slots($file['binary_id']), 'num', 'slot');
            $gap = 1;
            while (isset($slots[$gap])) {
                $gap++;
            }
            foreach ([$gap - 1, $gap + 1] as $slot) {
                $num = $slots[$slot] ?? 0;
                if ($num >= $first && $num <= $last) {
                    $rows[] = ['binary_id' => $file['binary_id'], 'num' => $num, 'gap' => $gap];
                }
            }
        }

        return $rows;
    }

    public function overviewOffset(): int
    {
        return (int) $this->db->query('SELECT next_num FROM progress WHERE id=4')->fetchColumn();
    }

    public function advanceOverview(int $offset): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO progress VALUES(4,?)')->execute([$offset]);
    }

    public function advanceAudit(int $owner): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO progress VALUES(2,?)')->execute([$owner]);
    }

    public function slots(int $owner): array
    {
        $q = $this->db->prepare('SELECT mid,slot,total,num FROM pending WHERE binary_id=?');
        $q->execute([$owner]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function record(string $id, int $number, bool $counterless, string $body): string
    {
        if ($this->known($id)) {
            return 'cached';
        }
        return $this->storeMetadata($id, $number, $counterless, $this->metadata($body));
    }

    public function storeMetadata(string $id, int $number, bool $counterless, ?array $entry): string
    {
        if (isset($entry[9]) && array_pop($entry)) {
            $this->db->prepare('INSERT OR IGNORE INTO parity_files VALUES(?)')->execute([$entry[0]]);
        }
        if ($this->known($id)) {
            return 'cached';
        }
        if ($entry !== null) {
            $digest = array_pop($entry);
            $this->db->prepare('INSERT OR IGNORE INTO names VALUES(?,?)')->execute([$entry[0], $digest]);
        }
        $this->db->prepare('INSERT INTO segments VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([hash('sha256', $id), $number, (int) $counterless, ...($entry ?? array_fill(0, 8, null))]);

        return $entry === null ? 'unusable' : 'valid';
    }

    /** @return list<int|string|bool>|null */
    public function metadata(string $body): ?array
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
            hash('crc32b', $data), $whole, hash('sha256', $f->header['name']), (bool) preg_match('/\.par2$/iD', $f->header['name'])];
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
        $this->verifiedSingle = [];
        $stats = ['pending_binaries' => (int) $this->db->query('SELECT COUNT(DISTINCT binary_id) FROM pending')->fetchColumn(),
            'pending_identities' => 0, 'pending_with_candidates' => 0, 'pending_gaps' => 0,
            'cached_articles' => (int) $this->db->query('SELECT COUNT(*) FROM segments')->fetchColumn(),
            'valid_parts' => 0, 'pending_parts' => 0, 'counterless_parts' => 0, 'conflicts' => 0,
            'pending_inconclusive' => 0, 'partial' => 0, 'coverage_only' => 0, 'verified_files' => 0, 'adjacent_hints' => 0,
            'one_gap_crc_verified' => 0, 'verified_pending_files' => 0, 'verified_counterless_slots' => 0];
        $rows = $this->db->query('SELECT s.*,p.binary_id,p.slot AS stored_slot,p.total AS stored_total,
            (SELECT COUNT(*) FROM pending q WHERE q.binary_id=p.binary_id) AS owner_parts
            FROM segments s LEFT JOIN pending p ON p.mid=s.mid
            WHERE s.identity IS NOT NULL ORDER BY s.identity,s.slot');
        $file = null;
        $finish = function () use (&$file, &$stats): void {
            if (! $file) {
                return;
            }
            $complete = $file['count'] === $file['total'];
            if ($file['bad'] || ($complete && $file['whole'] !== '' && sprintf('%08x', $file['crc']) !== $file['whole'])) {
                $stats['conflicts']++;
                return;
            }
            if ($file['owner'] !== null) {
                $stats['pending_identities']++;
                $stats['pending_with_candidates'] += (int) ($file['missing'] > 0);
                $stats['pending_gaps'] += $file['total'] - $file['count'];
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
                } elseif ($file['owner'] !== null) {
                    if ($file['expected'] + 1 === $file['total']) {
                        $stats['one_gap_crc_verified']++;
                        $this->verifiedSingle[$file['owner']] = true;
                    }
                    if ($file['missing'] === 0) {
                        return;
                    }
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
