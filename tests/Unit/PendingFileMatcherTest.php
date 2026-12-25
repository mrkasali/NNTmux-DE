<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\PendingFileMatcher;
use App\Services\YencService;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class PendingFileMatcherTest extends TestCase
{
    private function part(int $number, int $start, string $data, string $name = 'file.part01.rar'): string
    {
        return YencArticles::part($data, $name, 6, $number, $start, 2);
    }

    public function test_partial_chains_are_distinct_from_verified_files(): void
    {
        $matcher = new PendingFileMatcher(new YencService);
        foreach ([2, 3] as $n) {
            $matcher->observe(YencArticles::part('ab', 'name.bin', 8, $n, 2 * $n - 1, 4), 'A', $n, $n, 4);
        }
        self::assertSame(1, $matcher->report()['files_with_adjacent_parts_across_collections']);
        self::assertSame(1, $matcher->report()['partial']);
        self::assertSame(0, $matcher->report()['collections_in_verified_files']);
    }

    public function test_cross_collection_coverage_requires_whole_file_crc_for_verification(): void
    {
        $matcher = new PendingFileMatcher(new YencService);
        self::assertSame('valid_segment', $matcher->observe($this->part(1, 1, 'abc'), 'A', 1, 1, 2));
        self::assertSame(1, $matcher->report()['isolated']);
        $last = $this->part(2, 4, 'def').' crc32='.hash('crc32b', 'abcdef');
        $matcher->observe($last, 'A', 2, 2, 2);
        self::assertSame(1, $matcher->report()['crc_verified_files']);
        self::assertSame(2, $matcher->report()['collections_in_verified_files']);
        $matcher->observe($last, 'A', 3, 2, 2);
        self::assertSame(1, $matcher->report()['conflict']);
        self::assertSame(0, $matcher->report()['crc_verified_files']);
    }

    public function test_rejects_mismatches_and_bad_frames(): void
    {
        foreach ([$this->part(2, 3, 'cdef'), $this->part(2, 5, 'ef'), $this->part(2, 4, 'def').' crc32=00000000'] as $last) {
            $matcher = new PendingFileMatcher(new YencService);
            $matcher->observe($this->part(1, 1, 'abc'), 'A', 1, 1, 2);
            $matcher->observe($last, 'A', 2, 2, 2);
            self::assertSame(1, $matcher->report()['conflict']);
        }
        $matcher = new PendingFileMatcher(new YencService);
        $first = $this->part(1, 1, 'abc');
        self::assertSame('invalid_range_or_crc', $matcher->observe(substr($first, 0, -8).'00000000', 'A', 1, 1, 2));
        self::assertSame('conflicting_segment', $matcher->observe($first, 'A', 1, 2, 2));
        self::assertSame('conflicting_segment', $matcher->observe($first, 'B', 1, 1, 5));
        self::assertSame('ambiguous_frame', $matcher->observe($first."\n".$first, 'A', 1, 1, 2));
        self::assertSame('no_multipart_identity', $matcher->observe('opaque', 'A', 1, 1, 2));
    }

    public function test_no_merging_across_names_sizes_or_posters_and_no_false_crc_claims(): void
    {
        $matcher = new PendingFileMatcher(new YencService);
        $matcher->observe($this->part(1, 1, 'abc'), 'A', 1, 1, 2);
        $matcher->observe($this->part(2, 4, 'def'), 'B', 2, 2, 2);
        $matcher->observe($this->part(2, 4, 'def', 'other.rar'), 'A', 3, 2, 2);
        $matcher->observe(YencArticles::part('abc', 'file.part01.rar', 7, 1, 1, 2), 'A', 4, 1, 2);
        self::assertSame(4, $matcher->report()['isolated']);
        $last = str_replace(' total=2', '', $this->part(2, 4, 'def'));
        self::assertSame('valid_without_yenc_total', $matcher->observe($last, 'A', 5, 2, 2));
        self::assertSame(1, $matcher->report()['coverage_only']);
        self::assertSame(0, $matcher->report()['crc_verified_files']);
    }
}
