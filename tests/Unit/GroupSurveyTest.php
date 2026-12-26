<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\GroupSurvey;
use App\Services\Yenc\GroupYield;
use PHPUnit\Framework\TestCase;

final class GroupSurveyTest extends TestCase
{
    public function test_small_catalog_uses_only_complete_group_responses(): void
    {
        $client = new class {
            public function selectGroup($name)
            {
                return $name === 'missing' ? false : ['first' => '1', 'last' => '5000000000', 'group' => $name];
            }
        };
        self::assertSame([['name' => 'tv', 'first_record' => 1, 'last_record' => 5000000000]], GroupYield::activeRanges($client, ['tv']));
        self::assertNull(GroupYield::activeRanges($client, ['tv', 'missing']));
        self::assertNull(GroupYield::activeRanges($client, ["tv\n"]));
        self::assertNull(GroupYield::activeRanges($client, array_fill(0, 33, 'tv')));
        self::assertNull(GroupYield::activeRanges($client, []));
    }

    public function test_interleave_gives_each_group_a_turn_without_reordering_its_ranges(): void
    {
        $jobs = [1 => 'repair', 2 => 'first', 3 => 'second', 4 => 'new', 5 => 'other', 6 => 'later'];
        $owners = [1 => 'a', 2 => 'a', 3 => 'a', 4 => 'b', 5 => 'c', 6 => 'c'];
        self::assertSame([1 => 'repair', 4 => 'new', 5 => 'other', 2 => 'first', 6 => 'later', 3 => 'second'],
            GroupYield::interleave($jobs, $owners));
        self::assertSame([], GroupYield::interleave([], []));
        self::assertSame(['alt.binaries.tv.german', 'alt.binaries.hdtv.german', 'other'],
            GroupYield::prioritize(['other', 'alt.binaries.hdtv.german', 'alt.binaries.tv.german']));
    }

    public function test_range_scheduling_skips_busy_groups_and_resumes_after_completion(): void
    {
        $owners = [2 => 'alt.binaries.hdtv.german', 4 => 'alt.binaries.hdtv.german', 7 => 'alt.binaries.hdtv.german', 9 => 'other'];
        $running = [2 => true, 4 => true];
        self::assertSame(9, GroupYield::nextRange([7 => 1, 9 => 1], $owners, $running));
        self::assertNull(GroupYield::nextRange([7 => 1], $owners, $running));
        self::assertSame(9, GroupYield::nextRange([7 => 1, 9 => 1], $owners, $running, 8));
        self::assertSame(7, GroupYield::nextRange([7 => 1], $owners, $running, 8));
        self::assertNull(GroupYield::nextRange([7 => 1], array_fill(0, 8, $owners[7]), array_fill(0, 4, true), 8));
        self::assertSame(7, GroupYield::nextRange([7 => 1], $owners, [4 => true]));
        self::assertSame(7, GroupYield::nextRange([7 => 1], array_fill_keys([2,4,7], 'other'), $running));
    }

    public function test_verified_collision_requires_consistent_geometry_and_crc(): void
    {
        $key = static function (int $slot, int $begin, string $payload, string $name = 'a.rar', string $poster = 'p', int $group = 53, int $stored = 8, int $total = 3) {
            $header = ['From' => $poster, 'matches' => ['', 'Film yEnc', $slot, 3]];
            $length = strlen($payload);
            $end = $begin + $length - 1;
            $crc = hash('crc32b', $payload);
            $raw = "=ybegin part=$slot total=$total line=128 size=5 name=$name\r\n=ypart begin=$begin end=$end\r\n"
                .str_repeat('k', $length)."\r\n=yend size=$length part=$slot pcrc32=$crc\r\n";

            return \App\Services\Yenc\TotalConflict::isolationKey($header, $group, $stored, $raw, new \App\Services\YencService);
        };
        $first = $key(1, 1, 'AA');
        self::assertNotNull($first);
        self::assertSame($first, $key(2, 3, 'AA'));
        self::assertSame($first, $key(3, 5, 'A'));
        self::assertNotSame($first, $key(1, 1, 'AA', 'b.rar'));
        self::assertNotSame($first, $key(1, 1, 'AA', poster: 'q'));
        self::assertNotSame($first, $key(1, 1, 'AA', group: 54));
        self::assertNull($key(1, 1, 'BB'));
        self::assertNull($key(2, 2, 'AA'));
        self::assertNull($key(3, 4, 'AA'));
        self::assertNull($key(1, 1, 'AA', poster: ''));
        self::assertNull($key(1, 1, 'AA', stored: 3));
        self::assertNull($key(1, 1, 'AA', total: 8));
    }

    public function test_yenc_totals_are_diagnostic_only(): void
    {
        $parse = static fn (string $total) => \App\Services\Yenc\ArticleFrame::parse(
            "=ybegin part=2 $total line=128 size=8 name=test.rar\r\n=ypart begin=3 end=4\r\nxx\r\n=yend size=2 part=2\r\n"
        );
        foreach (['total=4' => 'matches_header', 'total=5' => 'matches_database', 'total=3' => 'different_total', '' => 'unknown_total'] as $tag => $expected) {
            self::assertSame($expected, \App\Services\Yenc\TotalConflict::classify($parse($tag), 2, 4, 5));
        }
        self::assertSame('different_slot', \App\Services\Yenc\TotalConflict::classify($parse('total=4'), 1, 4, 5));
        self::assertSame('missing_frame', \App\Services\Yenc\TotalConflict::classify(null, 2, 4, 5));
    }

    public function test_header_workers_reserve_backfill_and_postprocessing_capacity(): void
    {
        self::assertSame(1, GroupYield::headerWorkers(1, 1, 1));
        self::assertSame(2, GroupYield::headerWorkers(1, 2, 5));
        self::assertSame(8, GroupYield::headerWorkers(1, 2, 20));
        self::assertSame(['headers' => 8, 'backfill' => 4], GroupYield::workerPlan(1, 1, 50));
        self::assertSame(['headers' => 8, 'backfill' => 4], GroupYield::workerPlan(1, 1, 16));
        self::assertSame(['headers' => 6, 'backfill' => 9], GroupYield::workerPlan(1, 9, 16));
        self::assertSame(['headers' => 5, 'backfill' => 3], GroupYield::workerPlan(1, 1, 9));
        self::assertSame(['headers' => 5, 'backfill' => 4], GroupYield::workerPlan(1, 1, 10));
        for ($limit = 3; $limit <= 60; $limit++) {
            self::assertLessThan($limit, array_sum(GroupYield::workerPlan(1, 1, $limit)));
        }
        self::assertSame(['headers' => 3, 'backfill' => 2], GroupYield::workerPlan(1, 1, 6));
        self::assertSame(['headers' => 7, 'backfill' => 4], GroupYield::workerPlan(7, 4, 10));
        self::assertSame(['headers' => 1, 'backfill' => 1], GroupYield::workerPlan(1, 1, 1));
        self::assertSame(4, GroupYield::headerWorkers(4, 2, 7));
    }

    public function test_header_evidence_does_not_override_segment_gaps(): void
    {
        $files = [
            (object) ['name' => 'OnePiece.1111v2.German.1080p.mkv', 'filenumber' => 1, 'currentparts' => 4, 'totalparts' => 5, 'partsize' => 120000000],
            (object) ['name' => 'info.par2', 'filenumber' => 2, 'currentparts' => 1, 'totalparts' => 1, 'partsize' => 6000],
        ];
        $row = GroupYield::seriesEvidence('One.Piece.1111.720p', 2, $files);
        self::assertSame('missing_parts', $row['hold']);
        self::assertSame(5, $row['received']);
        self::assertSame(6, $row['expected']);
        self::assertSame(120000000, $row['payload_bytes']);
        self::assertSame('language', $row['subject_hint']);
        self::assertSame(['accepted' => 1], $row['file_hints']);
        $files[0]->currentparts = 5;
        self::assertNull(GroupYield::seriesEvidence('One.Piece', 2, $files)['hold']);
        self::assertSame('missing_files', GroupYield::seriesEvidence('One.Piece', 3, $files)['hold']);
    }

    public function test_target_hints_separate_blocked_and_untranslated_headers(): void
    {
        $client = new class {
            public function selectGroup($name) { return ['first' => 1, 'last' => 4]; }
            public function getXOVER($range)
            {
                return array_map(fn ($s) => ['Subject' => $s], [
                    'FamilyGuy.S20E01E02.German.1080p', 'FamilyGuy.S20E03.English.1080p',
                    'OnePiece.1101.German.720p.OST', 'OnePiece.1102.German.720p',
                ]);
            }
        };
        $result = GroupSurvey::sample($client, 'alt.binaries.tv.german');
        foreach (['family_guy_hints', 'family_guy_language', 'one_piece_blocked', 'one_piece_hints'] as $field) {
            self::assertSame(1, $result[$field]);
        }
        self::assertSame(2, $result['episode_hints']);
    }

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
