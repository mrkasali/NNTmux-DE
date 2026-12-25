<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\PartHandler;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Read-only replay. No original ingest log is assumed. */
final class StorageTrace
{
    private array $missing = [];
    private array $localSlots = [];
    private int $observations = 0;
    private array $patterns = [];

    public function __construct(private HeaderParser $parser) {}

    public function observe(array $rows, array $local, string $group): void
    {
        $this->parser->reset();
        foreach ($this->parser->parse($rows, $group)['headers'] as $row) {
            $id = trim($row['Message-ID'] ?? '', '<> ');
            if (isset($local[$id])) {
                $this->localSlots[self::slotKey($row)] = true;
                continue;
            }
            if ($id === '') {
                continue;
            }
            $this->observations++;
            $this->missing[$id] = $row;
        }
    }

    private static function slotKey(array $row): string
    {
        return hash('sha256', serialize([$row['matches'][1], $row['From'] ?? '', $row['matches'][2], $row['matches'][3]]));
    }

    public function classify(array $found, array $repair, int $group): array
    {
        $stats = ['observations' => $this->observations, 'unique' => count($this->missing),
            'invalid_part' => 0, 'same_group' => 0, 'other_group' => 0, 'repair_queue' => 0,
            'local_slot_hint' => 0, 'repeated_slot_hint' => 0, 'unexplained' => 0];
        $slots = [];
        foreach ($this->missing as $id => $row) {
            if (PartHandler::validationError($row) !== null) {
                $stats['invalid_part']++;
            } elseif (isset($found[$id])) {
                $stats[isset($found[$id][$group]) ? 'same_group' : 'other_group']++;
            } elseif (isset($repair[$row['Number']])) {
                $stats['repair_queue']++;
            } else {
                $stats['unexplained']++;
            }
            $key = self::slotKey($row);
            $stats['local_slot_hint'] += (int) isset($this->localSlots[$key]);
            $stats['repeated_slot_hint'] += (int) isset($slots[$key]);
            $slots[$key] = true;
        }

        return $stats;
    }

    public function report(int $group): array
    {
        $found = $repair = $ids = [];
        foreach ($this->missing as $id => $row) {
            if (PartHandler::validationError($row) === null) {
                $ids[] = $id;
                $ids[] = '<'.$id.'>';
            }
        }
        if ($ids) {
            // One lookup across the parts table, not a scan per observation.
            $parts = DB::table('parts as p')->join('binaries as b', 'b.id', '=', 'p.binaries_id')
                ->join('collections as c', 'c.id', '=', 'b.collections_id')
                ->whereIn('p.messageid', $ids)->select(['p.messageid', 'c.groups_id'])->cursor();
            foreach ($parts as $part) {
                $found[trim($part->messageid, '<> ')][$part->groups_id] = true;
            }
            $repair = array_flip(DB::table('missed_parts')->where('groups_id', $group)
                ->whereIn('numberid', array_column($this->missing, 'Number'))->pluck('numberid')->all());
        }

        return $this->classify($found, $repair, $group);
    }

    /** Partition the complete range. Advance all stripes without requesting article bodies. */
    public static function ranges(int $first, int $last, int $offset): array
    {
        $length = $last - $first + 1;
        $count = min(16, (int) ceil($length / 512));
        $ranges = [];
        for ($i = 0; $i < $count; $i++) {
            $low = $first + intdiv($length * $i, $count) + $offset;
            $end = $first + intdiv($length * ($i + 1), $count) - 1;
            if ($low <= $end) {
                $ranges[] = [$low, min($end, $low + 511)];
            }
        }

        return $ranges;
    }

    public function overview(object $client, GroupMetadataIndex $index, string $group, int $first, int $last, ?UploadSearch $search = null): array
    {
        $offset = $index->overviewOffset();
        $ranges = self::ranges($first, $last, $offset);
        if (! $ranges) {
            $offset = 0;
            $ranges = self::ranges($first, $last, 0);
        }
        $stats = ['windows' => count($ranges), 'rows' => 0, 'subject_rejected' => 0,
            'list_rejected' => 0, 'repeated_pattern' => 0, 'repeated_rejected' => 0];
        foreach ($ranges as [$low, $high]) {
            $rows = $client->getXOVER("$low-$high");
            if (! is_array($rows)) {
                throw new RuntimeException('Group header overview failed');
            }
            $this->parser->reset();
            $search?->consider($rows, $group);
            $stats['rows'] += count($rows);
            $result = $this->parser->parse($rows, $group);
            $stats['subject_rejected'] += $result['notYEnc'];
            $stats['list_rejected'] += $result['blacklisted'];
            foreach ($rows as $row) {
                $date = $row['Date'] ?? '';
                $time = is_numeric($date) ? (int) $date : strtotime((string) $date);
                $size = (int) ($row['Bytes'] ?? $row[':bytes'] ?? 0);
                $subject = trim($row['Subject'] ?? '');
                if (! $time || $size < 1 || $subject === '') {
                    continue;
                }
                $shape = preg_replace('/[a-zA-Z0-9]+/', '#', $subject);
                $key = hash('sha256', serialize([$shape, intdiv($time, 60), intdiv($size, 65536)]));
                if (isset($this->patterns[$key])) {
                    $stats['repeated_pattern']++;
                    $stats['repeated_rejected'] += (int) SkippedSegmentProbe::noCounter($subject);
                }
                $this->patterns[$key] = true;
            }
        }
        $index->advanceOverview($offset + 512);

        return $stats;
    }
}
