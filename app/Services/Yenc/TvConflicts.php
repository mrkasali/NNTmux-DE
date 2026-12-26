<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\SegmentSubject;
use App\Support\SubjectFileCounter;

/** Report evidence, never reconcile or attach parts by article number. */
final class TvConflicts
{
    /** Redis holds the most recent 256 events, including possible retries. */
    public static function parse(array $events): array
    {
        $articles = $bins = $counts = $seen = [];
        $invalid = 0;
        foreach ($events as $entry) {
            if (!preg_match('/^\d{1,19}(?::\d{1,19}){4}$/D', $entry)) {
                $invalid++;
                continue;
            }
            [$n, $id, $stored, $part, $total] = array_map('intval', explode(':', $entry));
            if (min($n, $id, $stored, $part) < 1 || $part > $total || $total === $stored) {
                $invalid++;
                continue;
            }
            $seen[$entry] = true;
            $bins[$id] = true;
            $counts[$stored.'->'.$total] = true;
            $articles[$n] ??= [$id, $stored, $part, $total];
        }
        ksort($articles, SORT_NUMERIC);
        return [$articles, ['events'=>count($events), 'invalid'=>$invalid, 'articles'=>count($articles),
            'exact_repeats'=>count($events)-$invalid-count($seen), 'binary_ids'=>count($bins),
            'total_pairs'=>count($counts)]];
    }

    /** LPUSH prepends new events. A full buffer may already have evicted old rows. */
    public static function originalBatch(array $events): ?array
    {
        if (count($events) < 46 || count($events) >= 256) {
            return null;
        }
        $oldest = array_slice($events, -46);
        [$records, $stats] = self::parse($oldest);
        if (count($records) !== 46 || $stats['binary_ids'] !== 2 || $stats['total_pairs'] !== 2) {
            return null;
        }
        foreach (array_slice($events, 0, -46) as $entry) {
            [$extra, $info] = self::parse([$entry]);
            $n = array_key_first($extra);
            if ($info['invalid'] || (isset($records[$n]) && $records[$n] !== $extra[$n])) {
                return null;
            }
        }
        return $oldest;
    }

    /** At most 16 windows of at most 256 article numbers. */
    public static function ranges(array $articles): array
    {
        $ranges = [];
        $first = null;
        foreach (array_keys($articles) as $n) {
            if ($first === null || $n - $first >= 256) {
                if (count($ranges) === 16) {
                    break;
                }
                $first = $n;
            }
            $ranges[$first] = $n;
        }
        return $ranges;
    }

    public static function compare(array $record, ?object $file, string $subject): string
    {
        [, $stored, $slot, $total] = $record;
        $matches = SegmentSubject::parse($subject);
        if (!$matches || (int) $matches[2] !== $slot || (int) $matches[3] !== $total) {
            return 'overview_changed';
        }
        if (!$file || (int) $file->totalparts !== $stored) {
            return 'database_changed';
        }
        if (strcasecmp(trim($file->name), trim($matches[1])) === 0) {
            return 'same_subject_different_total';
        }
        $counter = SubjectFileCounter::parse($matches[1]);
        if ($file->filenumber > 0 && (int) ($counter['filenumber'] ?? 0) === (int) $file->filenumber) {
            return 'same_file_number_different_subject';
        }
        return 'other_subject';
    }
}
