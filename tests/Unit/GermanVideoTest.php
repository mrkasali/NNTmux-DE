<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Support\GermanVideo;
use PHPUnit\Framework\TestCase;

final class GermanVideoTest extends TestCase
{
    public function test_positive_markers(): void
    {
        foreach ([
            [Category::MOVIE_HD, 'Film.2025.German.DL.1080p.BluRay'],
            [Category::TV_HD, 'Serie.S01E12.German.Dubbed.x264'],
            [Category::TV_UHD, 'Serie.S02.DEU.MULTi.2160p'],
            [Category::TV_ANIME, 'Anime.GER.720p'],
            [Category::TV_DOCU, 'Dokumentation.Deutsch.HDTV'],
            [Category::MOVIE_SD, 'Film.German.AC3.DVDRip.XviD'],
        ] as [$category, $name]) {
            self::assertTrue(GermanVideo::allows($category, $name, ''), $name);
            self::assertTrue(GermanVideo::allows($category, 'renamed', $name), $name);
        }
    }

    public function test_rejections(): void
    {
        $valid = 'Film.2026.German.1080p';
        foreach ([Category::XXX_HD, Category::MUSIC_VIDEO, Category::MUSIC_MP3, Category::TV_SPORT,
            Category::OTHER_HASHED, Category::OTHER_MISC, Category::PC_ISO, 9999, Category::TV_HD] as $cat) {
            self::assertFalse(GermanVideo::allows($cat, $valid, ''));
        }
        foreach (['Film.MULTi.DL.1080p', 'Film.English.German.Subs.720p', 'Film.GermanSubbed.1080p',
            'The.German.Doctor.2013.1080p', 'Film.Subs.German.720p', 'Film.German.1080p.srt',
            'Film.German.1080p.XXX', 'Film.German.1080p.flac', 'Film.German.Tonspur.720p',
            'Film.2024.Deutsch', 'Gladiator.2000.Deutsche.Untertitel.720p', 'Film.1080p.alt.binaries.german',
            'Film.English.1080p', 'Film.1080p.German.Sample', 'Film.German.1080p.Soundtrack'] as $name) {
            self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $name, ''), $name);
        }
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, 'XXX'));
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, '', 'alt.binaries.music'));
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, '', password: 1));
    }

    public function test_audio_metadata_has_priority_over_subtitles_and_title(): void
    {
        $row = ['categories_id' => Category::MOVIE_UHD, 'searchname' => 'Film.MULTi.2160p'];
        self::assertTrue(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'eng deu']));
        self::assertFalse(GermanVideo::acceptsDocument($row + ['media_subtitle_language' => 'German']));
        $row['searchname'] = 'Film.German.2160p';
        self::assertFalse(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'English']));
        self::assertTrue(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'und']));
    }
}
