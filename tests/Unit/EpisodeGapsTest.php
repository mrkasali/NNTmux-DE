<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\EpisodeGaps;
use App\Services\Binaries\WantedTitles;
use PHPUnit\Framework\TestCase;

final class EpisodeGapsTest extends TestCase
{
    private function row(string $number): array
    {
        return ['nzbstatus' => 1, 'categories_id' => 5040, 'size' => 350000000, 'totalpart' => 2,
            'group_name' => 'alt.binaries.demo', 'searchname' => "Beispiel.2009.$number.German.1080p.WEB"];
    }

    public function test_only_missing_strict_episodes_are_selected(): void
    {
        $gaps = new EpisodeGaps;
        foreach (['S02E04', 'S02E06', 'S02E06', 'S03E01', 'S00E01'] as $episode) {
            $gaps->observe($this->row($episode));
        }
        foreach (['passwordstatus' => 1, 'group_name' => 'alt.binaries.xxx', 'nzbstatus' => 0,
            'media_audio_language' => 'eng', 'categories_id' => 2040] as $key => $value) {
            $gaps->observe([$key => $value] + $this->row('S02E05'));
        }
        $plan = $gaps->plan();
        self::assertSame(['beispiel' => 1], $plan['counts']);
        self::assertSame(['alt.binaries.demo'], array_keys($plan['sources']));
        $matcher = new WantedTitles($plan['wishes']);
        self::assertNotNull($matcher->candidate('alt.binaries.demo', 'Beispiel.S02E05.German.1080p.mkv'));
        self::assertNull($matcher->candidate('alt.binaries.demo', 'Beispiel.S02E05.English.1080p.mkv'));
        self::assertNull($matcher->candidate('alt.binaries.demo', 'Beispiel.S02E04.German.1080p.mkv'));
        $gaps->observe($this->row('S02E05'));
        self::assertSame([], $gaps->plan()['wishes']);
    }

    public function test_catalog_and_ambiguous_series(): void
    {
        $gaps = new EpisodeGaps;
        $gaps->observe(['tmdb' => 42] + $this->row('S01E02'));
        self::assertSame([], $gaps->plan()['wishes']);
        $plan = $gaps->plan(static fn (int $id, string $title, int $season) => $id === 42 && $season === 1 ? [1, 2, 3, 3] : []);
        self::assertSame(['beispiel' => 2], $plan['counts']);
        $gaps->observe(['tmdb' => 43] + $this->row('S01E04'));
        self::assertSame([], $gaps->plan()['wishes']);
        self::assertSame(1, $gaps->plan()['skipped']);
    }

    public function test_parity_requires_one_consistent_episode_and_repack_marker(): void
    {
        $stem = 'tvs-tbbt-dd51-dl-18p-bd-x264-819-rp';
        $name = 'The.Big.Bang.Theory.S08E19.REPACK.German.1080p-TVS';
        $subject = $name.'.vol01+02.par2 (1/0)';
        self::assertSame($name, EpisodeGaps::parityTitle($stem, [$subject]));
        self::assertNull(EpisodeGaps::parityTitle($stem, [str_replace('REPACK.', '', $subject)]));
        self::assertNull(EpisodeGaps::parityTitle($stem, [str_replace('E19', 'E20', $subject)]));
        self::assertNull(EpisodeGaps::parityTitle($stem, [$subject, str_replace('E19', 'E20', $subject)]));
    }
}
