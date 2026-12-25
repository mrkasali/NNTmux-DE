<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use PDO;
use RuntimeException;

/** PAR 2.0 packet metadata only. Never write files supplied by an article. */
final class ParityEvidence
{
    public function __construct(private PDO $db, private YencService $decoder)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS par_seen(mid TEXT PRIMARY KEY);
            CREATE TABLE IF NOT EXISTS par_members(s TEXT, f TEXT, block INTEGER, PRIMARY KEY(s,f));
            CREATE TABLE IF NOT EXISTS par_files(s TEXT,f TEXT,identity TEXT,PRIMARY KEY(s,f,identity));
            CREATE TABLE IF NOT EXISTS par_blocks(s TEXT,exponent INTEGER,block INTEGER,PRIMARY KEY(s,exponent))');
    }

    public function seen(string $id): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM par_seen WHERE mid=?');
        $q->execute([hash('sha256', $id)]);

        return (bool) $q->fetchColumn();
    }

    public function observe(string $id, string $body): void
    {
        try {
            $data = $this->decoder->decode($body);
        } catch (RuntimeException) {
            return;
        }
        if (! is_string($data)) {
            return;
        }
        $this->db->beginTransaction();
        try {
            $pos = 0;
            for ($i = 0; $i < 4096 && ($p = strpos($data, "PAR2\0PKT", $pos)) !== false; $i++) {
                if (strlen($data) - $p < 64) {
                    break;
                }
                $pos = $p + 8;
                $length = unpack('P', $data, $p + 8)[1];
                if ($length < 64 || $length % 4 || $length > strlen($data) - $p) {
                    continue;
                }
                $pos = $p + $length;
                if (substr($data, $p + 16, 16) !== md5(substr($data, $p + 32, $length - 32), true)) {
                    continue;
                }
                $set = bin2hex(substr($data, $p + 32, 16));
                $type = substr($data, $p + 48, 16);
                $payload = substr($data, $p + 64, $length - 64);
                $this->packet($set, $type, $payload);
            }
            $this->db->prepare('INSERT OR IGNORE INTO par_seen VALUES(?)')->execute([hash('sha256', $id)]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function packet(string $set, string $type, string $body): void
    {
        $n = strlen($body);
        if ($type === "PAR 2.0\0Main\0\0\0\0" && $n >= 28 && md5($body) === $set) {
            [$block, $count] = array_values(unpack('Pblock/Vcount', $body));
            if ($block <= 0 || $block % 4 || $count > 32768 || ($n - 12) % 16 || $count * 16 > $n - 12) {
                return;
            }
            $q = $this->db->prepare('INSERT OR IGNORE INTO par_members VALUES(?,?,?)');
            for ($i = 0; $i < $count; $i++) {
                $q->execute([$set, bin2hex(substr($body, 12 + $i * 16, 16)), $block]);
            }
        } elseif ($type === "PAR 2.0\0FileDesc" && $n >= 60 && $n <= 572) {
            $name = rtrim(substr($body, 56), "\0");
            $size = unpack('P', $body, 48)[1];
            $file = bin2hex(substr($body, 0, 16));
            if ($size > 0 && $name !== '' && $file === md5(substr($body, 32, 24).$name)) {
                $this->db->prepare('INSERT OR IGNORE INTO par_files VALUES(?,?,?)')
                    ->execute([$set, $file, hash('sha256', $name."\0".$size)]);
            }
        } elseif ($type === "PAR 2.0\0RecvSlic" && $n >= 8) {
            $this->db->prepare('INSERT OR IGNORE INTO par_blocks VALUES(?,?,?)')
                ->execute([$set, unpack('V', $body)[1] % 65535, $n - 4]);
        }
    }

    public function report(array $anchors, array $verified = []): array
    {
        $stats = ['articles' => (int) $this->db->query('SELECT COUNT(*) FROM par_seen')->fetchColumn(),
            'recovery_blocks' => (int) $this->db->query('SELECT COUNT(*) FROM par_blocks')->fetchColumn(),
            'protected_hints' => 0, 'enough_for_gap_only' => 0, 'split_owner_hints' => 0, 'files' => []];
        $q = $this->db->prepare('SELECT s.* FROM pending p JOIN segments s ON s.mid=p.mid
            WHERE p.binary_id=? AND p.slot=s.slot AND p.total=s.total ORDER BY s.slot');
        $other = $this->db->prepare('SELECT 1 FROM segments s JOIN pending p ON s.mid=p.mid
            WHERE s.identity=? AND s.total=? AND s.slot=? AND p.binary_id<>? LIMIT 1');
        $sets = $this->db->prepare('SELECT m.block, COUNT(b.exponent) AS blocks FROM par_files f
            JOIN par_members m ON f.s=m.s AND f.f=m.f LEFT JOIN par_blocks b ON b.s=m.s AND b.block=m.block
            WHERE f.identity=? GROUP BY m.s,m.f,m.block');
        foreach (array_column($anchors, 'gap', 'binary_id') as $owner => $gap) {
            $q->execute([$owner]);
            $parts = $q->fetchAll(PDO::FETCH_ASSOC);
            $stats['files'][$owner] = ['gap' => $gap, 'checked' => count($parts),
                'split' => false, 'protected' => false, 'blocks_for_gap' => false, 'crc' => isset($verified[$owner])];
            if (! $parts || count(array_unique(array_column($parts, 'identity'))) !== 1) {
                continue;
            }
            $file = $parts[0];
            $other->execute([$file['identity'], $file['total'], $gap, $owner]);
            $stats['files'][$owner]['split'] = (bool) $other->fetchColumn();
            $stats['split_owner_hints'] += (int) $stats['files'][$owner]['split'];
            $sets->execute([$file['identity']]);
            $matches = $sets->fetchAll(PDO::FETCH_ASSOC);
            $stats['files'][$owner]['protected'] = (bool) $matches;
            $stats['protected_hints'] += (int) (bool) $matches;
            if (count($parts) !== $file['total'] - 1) {
                continue;
            }
            $bySlot = array_column($parts, null, 'slot');
            $start = $bySlot[$gap - 1]['hi'] ?? 0;
            $end = ($bySlot[$gap + 1]['lo'] ?? ($file['size'] + 1)) - 2;
            foreach ($matches as $set) {
                $block = $set['block'];
                if ($end >= $start && $set['blocks'] >= 1 + intdiv($end, $block) - intdiv($start, $block)) {
                    $stats['files'][$owner]['blocks_for_gap'] = true;
                    $stats['enough_for_gap_only']++;
                    break;
                }
            }
        }

        return $stats;
    }
}
