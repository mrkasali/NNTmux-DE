<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Services\Yenc\CandidateReview;
use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\GroupYield;
use App\Services\Yenc\ParityEvidence;
use App\Services\YencService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class CandidateReviewTest extends TestCase
{
    public function test_suffix_is_not_a_release_decision(): void
    {
        self::assertSame(['.mkv', 'Video'], CandidateReview::suffix('a.MKV'));
        self::assertSame(['.r01', 'Archiv/Teil'], CandidateReview::suffix('a.r01'));
        self::assertSame(['.par2', 'PAR2'], CandidateReview::suffix('a.vol01+01.par2'));
        self::assertSame(['.srt', 'Begleitdatei'], CandidateReview::suffix('a.srt'));
        self::assertSame(['-', 'unbekannt'], CandidateReview::suffix('opaque'));
    }

    public function test_per_group_totals_apply_the_current_policy_and_handle_missing_telemetry(): void
    {
        $movie = ['id' => 1, 'groups_id' => 2, 'group_name' => 'alt.binaries.demo', 'size' => 350000000,
            'totalpart' => 2, 'searchname' => 'Film.2025.German.1080p', 'categories_id' => Category::MOVIE_HD];
        $tv = ['id' => 2, 'searchname' => 'Serie.S01E19.German.720p', 'categories_id' => Category::TV_HD,
            'media_audio_language' => 'deu'] + $movie;
        $rows = [$movie, $movie, $tv, ['id' => 3, 'passwordstatus' => 1] + $movie];
        $counts = ['Artikelnummern' => [2 => ['Im Abruf enthalten' => 500000]],
            'Aufnahme' => [2 => ['Aufgenommen' => 2, 'Duplikat' => 6]]];
        [$active, $empty] = GroupYield::summarize([1 => 'other', 2 => 'alt.binaries.demo'], $rows, $counts);
        self::assertSame(1, $active['films']);
        self::assertSame(1, $active['series']);
        self::assertSame(1, $active['audio_de']);
        self::assertSame(1, $active['rejected']);
        self::assertSame(4.0, $active['per_million']);
        self::assertSame(25.0, $active['accept_pct']);
        self::assertNull($empty['per_million']);
        self::assertNull($empty['accept_pct']);
    }

    public function test_par2_spanning_articles_requires_full_contiguous_verified_data(): void
    {
        $db = new PDO('sqlite::memory:');
        $decoder = new YencService;
        new GroupMetadataIndex($db, $decoder);
        $par = new ParityEvidence($db, $decoder);
        $tail = str_repeat('a', 16)."PAR 2.0\0RecvSlic".pack('V', 1).'test';
        $packet = "PAR2\0PKT".pack('P', strlen($tail) + 32).md5($tail, true).$tail;
        $make = static fn ($value, $name, $start) => YencArticles::part(substr($value, $start), $name, strlen($value), 2, $start + 1, 2);
        $a = YencArticles::part(substr($packet, 0, 40), 'a.par2', strlen($packet), 1, 1, 2);
        $b = $make($packet, 'a.par2', 40);
        self::assertFalse($par->assemble([$a]));
        self::assertFalse($par->assemble([$b, $a]));
        self::assertFalse($par->assemble([$a, $make($packet, 'b.par2', 40)]));
        self::assertFalse($par->assemble([$a, $make($packet, 'a.par2', 41)]));
        self::assertFalse($par->assemble([$a, $b.' crc32=00000000']));
        self::assertFalse($par->assemble([$a, $make(substr($packet, 0, -1).'x', 'a.par2', 40)]));
        self::assertSame(0, $par->report([])['recovery_blocks']);
        self::assertTrue($par->assemble([$a, $b.' crc32='.hash('crc32b', $packet)]));
        self::assertSame(1, $par->report([])['recovery_blocks']);
    }
}
