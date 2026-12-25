<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\GroupSurvey;
use App\Services\Yenc\GroupYield;
use PHPUnit\Framework\TestCase;

final class GroupSurveyTest extends TestCase
{
    public function test_tiers_preserve_peers_and_all_groups(): void
    {
        $groups = ['alt.binaries.u4e', 'b', 'a', 'alt.binaries.barbarella'];
        self::assertSame([$groups[3], 'b', 'a', $groups[0]], GroupYield::prioritize($groups));
    }

    public function test_catalog_excludes_blocked_active_and_invalid_names(): void
    {
        $catalog = array_map(fn ($name) => ['group' => 'alt.binaries.'.$name],
            ['movies.german', 'audio.german', 'xxx.german', "german\r\n", 'milo', 'hdtv.german']);
        self::assertSame(['alt.binaries.milo', 'alt.binaries.movies.german'],
            GroupSurvey::candidates($catalog, ['alt.binaries.hdtv.german']));
    }

    public function test_topics_get_slots_even_when_dvd_groups_dominate(): void
    {
        $names = array_map(fn ($n) => 'dvd.german.'.$n, range(1, 30));
        $catalog = array_map(fn ($name) => ['group' => 'alt.binaries.'.$name],
            [...$names, 'tv', 'serien.de', 'hdtv', 'web-dl', 'german.webdl.tonspuren', 'dvd.image.xbox.german']);
        $result = GroupSurvey::candidates($catalog, []);
        self::assertCount(12, $result);
        self::assertSame(['alt.binaries.serien.de', 'alt.binaries.hdtv', 'alt.binaries.web-dl', 'alt.binaries.tv'],
            array_slice($result, 0, 4));
        self::assertNotContains('alt.binaries.german.webdl.tonspuren', $result);
        self::assertNotContains('alt.binaries.dvd.image.xbox.german', $result);
    }

    public function test_distinct_hints_without_body_or_release_admission(): void
    {
        $client = new class {
            public function selectGroup($name) { return ['first' => 1, 'last' => 12]; }
            public function getXOVER($range)
            {
                return array_map(fn ($s) => ['Subject' => $s], [
                    'Film.2025.German.HDTV.1080p.mkv yEnc (1/3)', 'Film.2025.German.HDTV.1080p.mkv yEnc (2/3)',
                    'Serie.S01E02.German.WEB-DL.720p.rar', 'Film.2024.German.Subs.720p', 'Test.German.2022.720p.par2',
                    'XXX.2023.German.1080p', 'Soundtrack.2023.German.720p', 'Film.2026.1080p',
                ]);
            }
        };
        self::assertSame(['state' => 'ok', 'headers' => 8, 'auxiliary' => 1, 'film_hints' => 1, 'episode_hints' => 1, 'hdtv_hints' => 1, 'webdl_hints' => 1],
            GroupSurvey::sample($client, 'alt.binaries.milo'));
    }
}
