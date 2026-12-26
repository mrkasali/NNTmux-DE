<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\WantedTitles;
use App\Services\Binaries\WantedQueue;
use PHPUnit\Framework\TestCase;

final class WantedTitlesTest extends TestCase
{
    public function test_strict_wishes(): void
    {
        $w = [
            'fg' => ['type' => 'tv', 'titles' => ['Family Guy', 'FamilyGuy'], 'season' => 5, 'episode' => 3],
            'op' => ['type' => 'tv', 'titles' => ['One Piece']],
            'movie' => ['type' => 'movie', 'titles' => ['Blaue Hügel', 'Blue Hills'], 'year' => 2025],
            'film2' => ['type' => 'movie', 'titles' => ['Blaue Hügel', 'Blue Hills'], 'year' => 2018],
            'remake' => ['type' => 'tv', 'titles' => ['Der Turm'], 'year' => 2022]
        ];
        $o = new WantedTitles($w);
        $cases = [
            'Family.Guy.S05E03.German.1080p.mkv' => 'fg',
            'Family Guy 5x03 Deutsch WEB-DL' => 'fg',
            'FamilyGuy.Staffel.5.Folge.3.German.720p' => 'fg',
            'One-Piece.S02E31.GermanDL.720p' => 'op',
            'Blue.Hills.2025.German.1080p' => 'movie',
            'Blaue.Huegel.2018.DEU.720p' => 'film2',
            'Der.Turm.2022.S01E05.Deutsch.720p' => 'remake',
            'Der.Turm.2023.S01E05.Deutsch.720p' => null,
            'Family.Guy.S05E04.GERMAN.1080p' => null,
            'Family.Guy.S05E03.German.Subs.1080p' => null,
            'Family.Guy.S05E03.English.1080p' => null,
            'Family.Guy.S05E03.German.1080p.sample.mkv' => null,
            'Family.Guy.S05E03.German.1080p.mp3' => null,
            'Family.Guy.S05E03.German.1080p.srt' => null,
            'Family.Guy.S05E03.German.1080p.nfo' => null,
            'Family.Guy.S05E03.MULTi.1080p' => null,
            'Family.Guy.S05E03.DL.1080p' => null,
            'Blue.Hills.2021.German.1080p' => null,
            'OtherFamily.Guy.S05E03.German.1080p' => null,
            'Family.Guy.S05E03.German.XXX.1080p' => null,
            'Family.Guy.S05E03.German.1080p.vol000.par2' => null,
            'Family.Guy.S05E03.German.1080p.subpack' => null,
        ];
        $cases['One.Piece.1098.German.1080p.mkv'] = 'op';
        $cases['One.Piece.2024.German.1080p.mkv'] = null;
        $cases['Family.Guy.S05E03.German.1080p.password.rar'] = null;
        $group = 'alt.binaries.tv.deutsch';
        foreach ($cases as $subject => $expected) {
            self::assertSame($expected, $o->candidate($group, $subject), $subject);
        }
        $title = array_key_first($cases);
        self::assertNull($o->candidate('alt.binaries.audio', $title));
        self::assertNull((new WantedTitles(['a' => $w['fg'], 'b' => $w['fg']]))->candidate($group, $title));
        $w['all'] = ['type' => 'tv', 'titles' => ['Family Guy']];
        $matcher = new WantedTitles($w);
        self::assertSame('fg', $matcher->candidate($group, $title));
        self::assertSame('all', $matcher->candidate($group, 'Family.Guy.S05.German.1080p.WEB-DL'));
    }

    public function test_fair_page(): void
    {
        $rows = array_map(fn ($id) => (object) ['id' => $id], range(1,8));
        $regular = array_slice($rows, 0, 4);
        self::assertSame([8,7,1,2], array_column(WantedQueue::prioritize($regular, array_reverse($rows), 4), 'id'));
        self::assertSame([2,3,1,4], array_column(WantedQueue::prioritize($regular, array_slice($rows,1), 4), 'id'));
        self::assertSame($regular, WantedQueue::prioritize($regular, [], 4));
    }

    public function test_movie_requires_year(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WantedTitles(['film' => ['type' => 'movie', 'titles' => ['Test']]]);
    }
}
