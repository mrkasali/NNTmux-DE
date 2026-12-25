<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\SkippedSegmentProbe;
use App\Services\YencService;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class SkippedSegmentProbeTest extends TestCase
{
    public function test_only_subjects_without_counters_are_sampled(): void
    {
        self::assertTrue(SkippedSegmentProbe::noCounter('random.subject'));
        self::assertTrue(SkippedSegmentProbe::noCounter('opaque yEnc'));
        foreach (['', 'file yEnc [1/2]', 'opaque (1/3)', 'file [2/4]', 'Usenet Index Post x', 'x yEnc (5/3)'] as $s) {
            self::assertFalse(SkippedSegmentProbe::noCounter($s));
        }
    }

    public function test_valid_neighbours_in_reverse_order_complete_file(): void
    {
        $probe = new SkippedSegmentProbe(new YencService);
        $anchor = YencArticles::part('cd', 'a', 6, 2, 3, 3);
        $first = YencArticles::part('ab', 'a', 6, 1, 1, 3);
        $last = YencArticles::part('ef', 'a', 6, 3, 5, 3).' crc32='.hash('crc32b', 'abcdef');
        $r = $probe->compare($anchor, 2, 3, ['z' => $last, 'x' => $first, 'y' => YencArticles::part('ab', 'b', 6, 1, 1, 3)]);
        self::assertSame(2, $r['adjacent_missing_slots']);
        self::assertSame(1, $r['crc_verified_files']);
        self::assertSame(1, $r['other_file']);
        self::assertSame(1, $probe->compare($anchor, 2, 3, ['x' => $first])['adjacent_missing_slots']);
        self::assertSame(1, $probe->compare($anchor, 1, 3, [])['invalid_anchor']);
    }

    public function test_gaps_duplicates_bad_checksums_and_wrong_totals_never_confirm_a_file(): void
    {
        $probe = new SkippedSegmentProbe(new YencService);
        $anchor = YencArticles::part('ab', 'a', 6, 1, 1, 2);
        $last = YencArticles::part('cdef', 'a', 6, 2, 3, 2);
        foreach ([
            ['x' => $last, 'y' => $last],
            ['x' => $last.' crc32=00000000'],
            ['x' => substr($last, 0, -8).'00000000'],
            ['x' => YencArticles::part('def', 'a', 6, 2, 4, 2)],
            ['x' => YencArticles::part('cd', 'a', 6, 2, 3, 3)],
            ['x' => $anchor],
        ] as $rows) {
            $r = $probe->compare($anchor, 1, 2, $rows);
            self::assertSame(1, $r['ambiguous_anchor']);
            self::assertSame(0, $r['crc_verified_files'] ?? 0);
        }
        $r = $probe->compare($anchor, 1, 2, ['x' => $last]);
        self::assertSame(1, $r['coverage_without_file_crc']);
        self::assertSame(0, $r['crc_verified_files']);
    }
}
