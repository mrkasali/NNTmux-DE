<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\EpisodeGaps;
use App\Services\Binaries\WantedHistory;
use App\Support\GermanVideo;
use App\Support\NzbSourceGroups;
use PHPUnit\Framework\TestCase;

final class NzbSourceGroupsTest extends TestCase
{
    private string|false $before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->before = getenv('NNTMUX_DE_SOURCE_GROUPS');
        putenv('NNTMUX_DE_SOURCE_GROUPS=alt.binaries.demo, ALT.BINARIES.TEST,alt.binaries.demo');
    }

    protected function tearDown(): void
    {
        putenv('NNTMUX_DE_SOURCE_GROUPS'.($this->before === false ? '' : '='.$this->before));
        parent::tearDown();
    }

    public function test_exact_sources_override_old_hints_and_cached_slots(): void
    {
        $old = 'alt.binaries.demo.extra';
        $expected = ['alt.binaries.demo', 'alt.binaries.test'];
        self::assertFalse(NzbSourceGroups::allows($old));
        self::assertTrue(NzbSourceGroups::allows('ALT.BINARIES.TEST'));
        self::assertSame($expected, WantedHistory::groups([['type' => 'tv', 'titles' => ['Demo']]], [[$old]]));
        self::assertSame($expected[0], EpisodeGaps::source([$old, ...$expected], 0, 0));
        self::assertNull(EpisodeGaps::source([$old, ...$expected], 2, 0));
    }

    public function test_old_episodes_still_count_but_only_import_sources_are_searched(): void
    {
        $gaps = new EpisodeGaps;
        foreach (['S02E04', 'S02E06'] as $episode) {
            $row = ['nzbstatus' => 1, 'categories_id' => 5040, 'size' => 350000000, 'totalpart' => 2,
                'group_name' => 'alt.binaries.old', 'searchname' => "Beispiel.2009.$episode.German.1080p.WEB"];
            self::assertTrue(GermanVideo::acceptsDocument($row));
            $gaps->observe($row);
        }
        $plan = $gaps->plan();
        self::assertCount(1, $plan['wishes']);
        self::assertSame(NzbSourceGroups::names(), array_keys($plan['sources']));
        foreach ($plan['sources'] as $targets) {
            self::assertSame(array_keys($plan['wishes']), array_keys($targets));
        }
    }

    public function test_invalid_config_never_falls_back_to_discovery(): void
    {
        foreach (['', 'alt.binaries.*', 'alt.binaries.demo,alt.binaries.xxx', 'alt.binaries.demo,'] as $raw) {
            putenv('NNTMUX_DE_SOURCE_GROUPS='.$raw);
            self::assertSame([], NzbSourceGroups::names());
            self::assertFalse(NzbSourceGroups::allows('alt.binaries.demo'));
        }
        putenv('NNTMUX_DE_SOURCE_GROUPS');
        self::assertNull(NzbSourceGroups::names());
    }
}
