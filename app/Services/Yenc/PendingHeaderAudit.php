<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\HeaderParser;
use App\Services\Binaries\SegmentSubject;

final class PendingHeaderAudit
{
    public array $stats = [
        'windows' => 0, 'overview_gaps' => 0, 'anchor_missing' => 0, 'anchor_changed' => 0,
        'anchor_rejected' => 0, 'accepted' => 0, 'subject_rejected' => 0, 'list_rejected' => 0,
        'accepted_absent' => 0, 'matching_gap' => 0, 'matching_gap_blocked' => 0,
        'same_poster' => 0, 'within_10s' => 0, 'within_60s' => 0, 'unknown_time' => 0,
        'near_8' => 0, 'comparable_pairs' => 0, 'rejected_same_identity_gap' => 0, 'accepted_same_identity_gap' => 0,
    ];

    private array $pairs = [];

    public function __construct(private HeaderParser $parser) {}

    /** Counts observations per anchor. Overlapping windows can see the same header. */
    public function inspect(int $n, array $map, array $slots, array $local, string $group, int $width, ?GroupMetadataIndex $index = null): array
    {
        $this->stats['windows']++;
        $this->stats['overview_gaps'] += $width - count($map);
        if (! isset($map[$n])) {
            $this->stats['anchor_missing']++;

            return [];
        }
        $anchor = $map[$n];
        $id = trim($anchor['Message-ID'] ?? '', '<> ');
        $ref = SegmentSubject::parse($anchor['Subject'] ?? '');
        $stored = array_column($slots, 'slot', 'mid');
        $digest = hash('sha256', $id);
        if (! isset($stored[$digest]) || ! $id) {
            $this->stats['anchor_changed']++;

            return [];
        }
        $total = (int) $slots[0]['total'];
        $this->parser->reset();
        if (! $ref || (int) $ref[2] !== (int) $stored[$digest] || (int) $ref[3] !== $total
            || ! $this->parser->parse([$anchor], $group)['headers']) {
            $this->stats['anchor_rejected']++;

            return [];
        }
        $rank = [];
        $start = self::date($anchor);
        $occupied = array_flip($stored);
        foreach ($map as $number => $row) {
            $mid = trim($row['Message-ID'] ?? '', '<> ');
            if (! $mid || isset($stored[hash('sha256', $mid)])) {
                continue;
            }
            $this->parser->reset();
            $parsed = $this->parser->parse([$row], $group);
            $blocked = $parsed['blacklisted'] > 0;
            $accepted = (bool) $parsed['headers'];
            $this->stats[$blocked ? 'list_rejected' : ($accepted ? 'accepted' : 'subject_rejected')]++;
            if (isset($local[$mid])) {
                continue;
            }
            $this->stats['accepted_absent'] += (int) $accepted;
            $m = SegmentSubject::parse($row['Subject'] ?? '');
            $match = $m && $m[1] === $ref[1] && (int) $m[3] === $total && ! isset($occupied[(int) $m[2]]);
            if ($blocked) {
                $this->stats['matching_gap_blocked'] += (int) $match;
                continue;
            }
            $this->stats['matching_gap'] += (int) $match;
            $same = ! empty($anchor['From']) && $anchor['From'] === ($row['From'] ?? null);
            $time = self::date($row);
            $delta = $start && $time ? abs($start - $time) : PHP_INT_MAX;
            $distance = abs($n - $number);
            $this->stats['same_poster'] += (int) $same;
            $this->stats['within_10s'] += (int) ($delta <= 10);
            $this->stats['within_60s'] += (int) ($delta <= 60);
            $this->stats['unknown_time'] += (int) ($delta === PHP_INT_MAX);
            $this->stats['near_8'] += (int) ($distance <= 8);
            $this->pairs[] = [$id, $mid, $accepted, $occupied, (int) $ref[2], $total];
            if ($index && $index->known($mid)) {
                continue;
            }
            if ($match || (! $accepted && ($same || $delta <= 60 || $distance <= 8))) {
                $rank[$number] = ($match ? 10000 : 0) + ($same ? 1000 : 0)
                    + ($delta <= 60 ? 100 - $delta : 0) + $width - $distance;
            }
        }
        arsort($rank, SORT_NUMERIC);

        return [$n => 20000] + array_slice($rank, 0, 4, true);
    }

    private static function date(array $row): int
    {
        $value = trim((string) ($row['Date'] ?? ''));

        return is_numeric($value) ? (int) $value : (int) strtotime($value);
    }

    public function report(GroupMetadataIndex $index): array
    {
        $stats = $this->stats;
        foreach ($this->pairs as [$id, $mid, $accepted, $occupied, $slot, $total]) {
            $other = $index->matchingSlot($id, $mid, $slot, $total);
            $stats['comparable_pairs'] += (int) ($other !== null);
            if ($other && ! isset($occupied[$other])) {
                $stats[$accepted ? 'accepted_same_identity_gap' : 'rejected_same_identity_gap']++;
            }
        }

        return $stats;
    }
}
