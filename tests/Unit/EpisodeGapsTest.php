<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\EpisodeGaps;
use App\Services\Binaries\WantedTitles;
use PHPUnit\Framework\TestCase;

final class EpisodeGapsTest extends TestCase
{
    public function test_only_paced_fast_sources_get_more_blocks(): void
    {
        self::assertSame(12, EpisodeGaps::blocks(true, []));
        self::assertSame(4, EpisodeGaps::blocks(true, ['level' => 1]));
        self::assertSame(4, EpisodeGaps::blocks(false, []));
    }

    public function test_exact_compact_titles_keep_strict_requirements(): void
    {
        $wish = ['type' => 'tv', 'titles' => ['family guy'], 'season' => 2, 'episode' => 6];
        $plan = ['gap' => $wish, 'other' => ['episode' => 7] + $wish];
        $matcher = new WantedTitles(EpisodeGaps::aliases($plan));
        self::assertSame(['family guy'], $plan['gap']['titles']);
        $group = 'alt.binaries.demo';
        foreach (['FamilyGuy.S02E06', 'Family.Guy.Season.2.Episode.6', 'FamilyGuy.Staffel02.Folge06'] as $name) {
            $subject = $name.'.German.1080p.WEB.mkv';
            self::assertTrue($matcher->possible($subject));
            self::assertSame('gap', $matcher->candidate($group, $subject));
        }
        foreach (['S02E08.German', 'S02E06.English', 'S02E06.German.Password', 'S02E06.German.Subs',
            'S02E06.German.Sample', 'S02E06.German.Audio.Only', 'S02E06.German.XXX'] as $suffix) {
            self::assertNull($matcher->candidate($group, "FamilyGuy.$suffix.1080p.WEB.mkv"));
        }
        $plan['collision'] = ['titles' => ['famil yguy']] + $wish;
        self::assertSame($plan, EpisodeGaps::aliases($plan));
    }

    public function test_parallel_slots_do_not_repeat_or_omit_sources(): void
    {
        $groups = ['a', 'b', 'c', 'd', 'e'];
        $select = static fn (array $sources, int $minute) => array_map(
            static fn ($slot) => EpisodeGaps::source($sources, $slot, $minute),
            range(0, EpisodeGaps::WORKERS - 1)
        );
        self::assertSame($groups, $select($groups, 123));
        self::assertSame(['a', 'b', null, null, null], $select(['a', 'b', 'a'], 0));
        self::assertSame([null, null, null, null, null], $select([], 1));
        self::assertNull(EpisodeGaps::source($groups, 5, 0));
        self::assertNull(EpisodeGaps::source($groups, -1, 0));
        $more = [...$groups, 'f', 'g'];
        self::assertSame($groups, $select($more, 0));
        self::assertSame(['f', 'g', 'c', 'd', 'e'], $select($more, 1));
    }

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
        self::assertSame(0, $gaps->filled($plan['wishes']));
        self::assertSame(0, (new EpisodeGaps)->filled($plan['wishes']));
        $gaps->observe($this->row('S02E05'));
        self::assertSame(1, $gaps->filled($plan['wishes']));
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
        $gaps->observe(['tmdb' => 43] + $this->row('S01E03'));
        self::assertSame(0, $gaps->filled($plan['wishes']));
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
