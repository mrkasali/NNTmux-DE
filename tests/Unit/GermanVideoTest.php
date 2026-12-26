<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Support\GermanVideo;
use PHPUnit\Framework\TestCase;

final class GermanVideoTest extends TestCase
{
    public function test_complete_episode_file_needs_its_own_strict_evidence(): void
    {
        $name = 'Family.Guy.S22E03.German.DL.1080p.WEB-DL';
        $file = $name.'.mkv';
        self::assertSame($name, GermanVideo::episodeFile($file, 200000000, 20, 20));
        self::assertSame($name, GermanVideo::episodeFile('[1/2] "'.$file.'" yEnc', 200000000, 20, 20));
        foreach (['Family.Guy.S22E03.1080p.mkv', 'Family.Guy.S22E03.German.Subs.1080p.mkv',
            $file.'.par2', $name.'.rar', $name.'.sample.mkv', $name.'.S22E04.mkv',
            $name.'.xxx.mp4', $name.'.tonspur.mkv', $name.'.password.mkv', 'opaque.German.1080p.mkv'] as $bad) {
            self::assertNull(GermanVideo::episodeFile($bad, 200000000, 20, 20), $bad);
        }
        self::assertNull(GermanVideo::episodeFile($file, 200000000, 20, 19));
        self::assertNull(GermanVideo::episodeFile($file, 200000000, 0, 0));
        self::assertNull(GermanVideo::episodeFile($file, 99999999, 20, 20));
    }

    public function test_only_complete_and_unambiguous_named_payloads_can_identify_opaque_posts(): void
    {
        $hash = str_repeat('af', 16);
        foreach (['Family.Guy.S22E03.German.DL.1080p.WEB-DL', 'One.Piece.[S01E12].German.720p',
            'Family.Guy.Staffel.5.Folge.3.Deutsch.1080p', 'One.Piece.2023.S01E02.German.1080p'] as $name) {
            foreach (['', '[02/10] ', $hash.' - ', '['.$hash.'] '] as $prefix) {
                $subject = \App\Services\Binaries\SegmentSubject::parse($prefix.$name.'.mkv yEnc (1/20)')[1];
                self::assertSame($name, GermanVideo::episodeFile($subject, 200000000, 20, 20), $subject);
            }
        }
        $file = 'Family.Guy.S22E03.German.1080p.mkv';
        foreach ([$hash.'.mkv yEnc', 'One.Piece "'.$file.'" yEnc', 'S02E02 "'.$file.'" yEnc',
            'German "Family.Guy.S22E03.1080p.mkv" yEnc', 'Other.mkv "'.$file.'" yEnc',
            $hash.' - '.$file.'.par2 yEnc', $hash.' - '.$file.'.exe yEnc',
            'Family.Guy.S22E03.E04.German.1080p.mkv yEnc', 'password "'.$file.'" yEnc',
            'Family.Guy.S22E03.German.Subs.1080p.mkv yEnc'] as $bad) {
            self::assertNull(GermanVideo::episodeFile($bad, 200000000, 20, 20), $bad);
        }
    }

    public function test_series_metrics_only_use_fixed_keys_and_preserve_totals(): void
    {
        $stats = new \App\Support\VideoFilterStats;
        $stats->admission(10, 'language', 'opaque', 'FamilyGuy.S20E01');
        $stats->admission(10, 'language', 'One_Piece.1100', 'One.Piece.1100');
        $stats->admission(10, 'language', 'Someone.Piecewise', 'private subject');
        self::assertSame(['Aufnahme|10|language' => 3, 'Serie family_guy|10|language' => 1,
            'Serie one_piece|10|language' => 1], (new \ReflectionProperty($stats, 'counts'))->getValue($stats));
    }

    public function test_explicit_series_classification_keeps_final_filter(): void
    {
        foreach ([
            'Family.Guy.S22E03.German.DL.1080p.WEB-DL' => Category::TV_HD,
            'Family Guy Staffel 8 Deutsch 576p' => Category::TV_SD,
            'One.Piece.1100.German.1080p' => Category::TV_ANIME,
            'One_Piece_Folge_0123_Deutsch_720p' => Category::TV_ANIME,
            'One.Piece.S01E01.German.2160p' => Category::TV_UHD,
            'FamilyGuy (1999) S23E01E02 German WEB-DL 1080p' => Category::TV_HD,
            'Family.Guy.[S21E08E09].DEU.720p' => Category::TV_HD,
            'OnePiece - [1101v2] German Dub 1080p' => Category::TV_ANIME,
            'One Piece (1999) S01E1102 German 1080p' => Category::TV_ANIME,
            'One.Piece.2023.S01E02.German.1080p' => Category::TV_HD,
        ] as $title => $expected) {
            $category = GermanVideo::seriesCategory(Category::OTHER_MISC, $title, '');
            self::assertSame($expected, $category);
            self::assertTrue(GermanVideo::allows($category, $title, '', 150000000, 2));
            self::assertFalse(GermanVideo::allows($category, $title, '', 150000000, 2, '', 1));
            self::assertFalse(GermanVideo::allows($category, $title, '', 150000000, 2, '', 0, 'eng'));
            self::assertFalse(GermanVideo::allows($category, $title, '', 90000000, 2));
        }
        foreach (['One.Piece.2023.German.1080p', 'One.Piece.1080p.German', 'One.Piece.1100.German.Subs.1080p',
            'OnePiece [02/12] German 1080p', 'OnePiece (2023) German 720p', 'OnePiece 700 MB German HDTV',
            'FamilyGuy.S01E01E02.German.Subs.720p', 'OnePiece.Movie.1100.German.720p', 'OnePiece.1100v2.GerSub.720p',
            'OnePiece.1100v2.German.1080p.MP3', 'FamilyGuy.S01E01E02.1080p.MULTi',
            'One.Piece.1100.German.OST.1080p', 'Family.Guy.S01E01.English.720p', 'Family.Guy.S01E01.German.720p.XXX'] as $name) {
            self::assertSame(Category::OTHER_MISC, GermanVideo::seriesCategory(Category::OTHER_MISC, $name, ''));
        }
        self::assertSame(Category::OTHER_HASHED, GermanVideo::seriesCategory(Category::OTHER_HASHED, 'One.Piece.1111.German.1080p', ''));
    }

    public function test_decision_reports_the_first_failing_rule(): void
    {
        $film = 'Film.2025.German.1080p';
        foreach ([
            ['accepted', Category::MOVIE_HD, $film, 300_000_000],
            ['hashed', Category::OTHER_HASHED, $film, 300_000_000],
            ['film_size', Category::MOVIE_HD, $film, 299_999_999],
            ['tv_size', Category::TV_HD, $film, 99_999_999],
            ['episode', Category::TV_HD, $film, 100_000_000],
            ['language', Category::MOVIE_HD, 'Film.2025.1080p', 300_000_000],
            ['video', Category::MOVIE_HD, 'Film.2025.German', 300_000_000],
            ['blocked', Category::MOVIE_HD, $film.'.XXX', 300_000_000],
        ] as [$expected, $category, $title, $size]) {
            self::assertSame($expected, GermanVideo::decision($category, $title, '', $size, 2));
            self::assertSame($expected === 'accepted', GermanVideo::allows($category, $title, '', $size, 2));
        }
    }

    public function test_payload_limits_and_single_auxiliary_files(): void
    {
        $film = 'Film.2025.German.1080p';
        $episode = 'Serie.S01E19.German.720p';
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $film, '', 299_999_999, 1));
        self::assertFalse(GermanVideo::allows(Category::TV_HD, $episode, '', 99_999_999, 1));
        self::assertTrue(GermanVideo::allows(Category::TV_HD, $episode, '', 100_000_000, 1));
        foreach (['nfo', 'sfv', 'vol01+02.par2', 'sample.mkv', 'trailer.mp4'] as $suffix) {
            self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $film, '"test.'.$suffix.'" yEnc', 400_000_000, 1));
        }
        self::assertTrue(GermanVideo::allows(Category::MOVIE_SD, $film, '"test.par2" yEnc', 400_000_000, 73));
        self::assertFalse(GermanVideo::auxiliary('"test.part03.rar" yEnc'));
        self::assertFalse(GermanVideo::acceptsDocument(['categories_id' => Category::MOVIE_HD, 'searchname' => $film, 'size' => 20_000_000, 'totalpart' => 1]));
    }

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
            self::assertTrue(GermanVideo::allows($category, $name, '', 300_000_000, 1), $name);
            self::assertTrue(GermanVideo::allows($category, 'renamed', $name, 300_000_000, 1), $name);
        }
    }

    public function test_rejections(): void
    {
        $valid = 'Film.2026.German.1080p';
        foreach ([Category::XXX_HD, Category::MUSIC_VIDEO, Category::MUSIC_MP3, Category::TV_SPORT,
            Category::OTHER_HASHED, Category::OTHER_MISC, Category::PC_ISO, 9999, Category::TV_HD] as $cat) {
            self::assertFalse(GermanVideo::allows($cat, $valid, '', 300_000_000, 1));
        }
        foreach (['Film.MULTi.DL.1080p', 'Film.English.German.Subs.720p', 'Film.GermanSubbed.1080p',
            'The.German.Doctor.2013.1080p', 'Film.Subs.German.720p', 'Film.German.1080p.srt',
            'Film.German.1080p.XXX', 'Film.German.1080p.flac', 'Film.German.Tonspur.720p',
            'Film.2024.Deutsch', 'Gladiator.2000.Deutsche.Untertitel.720p', 'Film.1080p.alt.binaries.german',
            'Film.English.1080p', 'Film.1080p.German.Sample', 'Film.German.1080p.Soundtrack'] as $name) {
            self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $name, '', 300_000_000, 1), $name);
        }
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, 'XXX', 300_000_000, 1));
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, '', 300_000_000, 1, 'alt.binaries.music'));
        self::assertFalse(GermanVideo::allows(Category::MOVIE_HD, $valid, '', 300_000_000, 1, password: 1));
    }

    public function test_audio_metadata_has_priority_over_subtitles_and_title(): void
    {
        $row = ['size' => 300_000_000, 'totalpart' => 1, 'categories_id' => Category::MOVIE_UHD, 'searchname' => 'Film.MULTi.2160p'];
        self::assertTrue(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'eng deu']));
        self::assertFalse(GermanVideo::acceptsDocument($row + ['media_subtitle_language' => 'German']));
        $row['searchname'] = 'Film.German.2160p';
        self::assertFalse(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'English']));
        self::assertTrue(GermanVideo::acceptsDocument($row + ['media_audio_language' => 'und']));
    }
}
