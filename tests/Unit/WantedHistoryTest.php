<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\WantedHistory;
use PHPUnit\Framework\TestCase;

final class WantedHistoryTest extends TestCase
{
    public function test_combines_observed_groups_with_fallbacks_without_duplicates(): void
    {
        $names = WantedHistory::groups([
            'g' => ['type' => 'tv', 'titles' => ['Family Guy', 'FamilyGuy']],
            'p' => ['type' => 'tv', 'titles' => ['One.Piece']],
        ], ['g' => ['alt.binaries.audio', 'alt.binaries.hdtv.german']]);
        self::assertSame(['alt.binaries.hdtv.german', 'alt.binaries.anime.german', 'alt.binaries.dvd.german',
            'alt.binaries.barbarella', 'alt.binaries.tv.deutsch', 'alt.binaries.tv.german'], $names);
        self::assertSame(['a', 'b'], WantedHistory::rotate(['a', 'b', 'c'], 3, 2));
        self::assertSame(['c', 'a'], WantedHistory::rotate(['a', 'b', 'c'], 2, 2));
        self::assertSame(['a'], WantedHistory::rotate(['a'], 33, 2));
        self::assertSame([], WantedHistory::rotate([], 4, 2));
        self::assertSame([], WantedHistory::rotate(['a'], 4, 0));
        self::assertContains('alt.binaries.test', WantedHistory::groups([
            'm' => ['type' => 'movie', 'titles' => ['Film'], 'year' => 2020],
        ], ['m' => ['alt.binaries.test']]));
    }

    public function test_refill_preserves_live_capacity_and_tracks_groups_across_rounds(): void
    {
        self::assertSame([2, []], WantedHistory::capacity(8, [], false));
        self::assertSame([4, []], WantedHistory::capacity(8, [], true));
        self::assertSame([0, []], WantedHistory::capacity(1, [], true));
        self::assertSame([2, []], WantedHistory::capacity(5, [3, 'regular'], true));
        $keys = ['wanted:a', 'regular', 1, 'wanted:b:7'];
        self::assertSame([2, ['a', 'b']], WantedHistory::capacity(8, $keys, true));
        self::assertSame([0, ['a', 'b']], WantedHistory::capacity(4, $keys, true));
        self::assertSame([0, ['a', 'b']], WantedHistory::capacity(2, $keys, false));
    }

    public function test_paired_overviews_keep_the_checkpoint_boundary(): void
    {
        $rows = array_map(fn ($n) => ['Number' => (string) $n], [5001, 1000, 1001, 3000, 3001, 5000]);
        [$upper, $lower] = WantedHistory::split($rows, 1001, 5000);
        self::assertSame(['3001', '5000'], array_column($upper, 'Number'));
        self::assertSame(['1001', '3000'], array_column($lower, 'Number'));
        self::assertSame([[], $lower], WantedHistory::split($lower, 1001, 5000));
    }

    public function test_subject_prefilter_preserves_aliases_and_unicode(): void
    {
        $titles = new \App\Services\Binaries\WantedTitles([
            'g' => ['type' => 'tv', 'titles' => ['Family Guy', 'FamilyGuy']],
            'm' => ['type' => 'movie', 'year' => 2020, 'titles' => ['Hügel']],
        ]);
        foreach (['FAMILY.Guy', 'FamilyGuy', 'Hügel', 'Huegel', 'HUEGEL'] as $name) {
            self::assertTrue($titles->possible($name.'.German.1080p.mkv yEnc (1/3)'));
        }
        self::assertFalse($titles->possible('Andere.Serie.German.1080p.mkv yEnc (1/3)'));
        self::assertTrue($titles->possible('Family.Guy.S01E01.German.Subs.1080p'));
        self::assertNull($titles->candidate('alt.binaries.tv.deutsch', 'Family.Guy.S01E01.German.Subs.1080p'));
    }

    public function test_old_block_needs_only_valid_dates_before_cutoff(): void
    {
        $edge = 1780000000;
        $rows = [['Date' => (string) ($edge - 1)], ['Date' => gmdate(DATE_RFC2822, $edge - 10)]];
        self::assertTrue(WantedHistory::older($rows, $edge));
        self::assertFalse(WantedHistory::older([], $edge));
        foreach ([$edge, $edge + 1, null, '', 'not a date'] as $date) {
            self::assertFalse(WantedHistory::older([...$rows, ['Date' => $date]], $edge));
        }
    }
}
