<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Category;
use App\Services\Categorization\Categorizers\BookCategorizer;
use App\Services\Categorization\Categorizers\MovieCategorizer;
use App\Services\Categorization\Categorizers\MusicCategorizer;
use App\Services\Categorization\Categorizers\TvCategorizer;
use App\Services\Categorization\ReleaseContext;
use App\Services\MovieService;
use App\Support\GermanContent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class GermanContentTest extends TestCase
{
    public function test_language_markers(): void
    {
        foreach (['Film.German.DL', 'Serie_DEUTSCH', '[GER]', 'DEU-ENG', 'MULTi.GermanDubbed'] as $name) {
            self::assertTrue(GermanContent::matches($name), $name);
        }
        foreach (['Germany', 'Germania', 'MULTi.DL', 'Film.WEB-DL', 'English.German.Subs', 'GerSub', 'Film.de'] as $name) {
            self::assertFalse(GermanContent::matches($name), $name);
        }
    }

    public function test_media_categories_are_preserved(): void
    {
        foreach ([
            [new MovieCategorizer, 'Test.2024.German.DL.1080p.BluRay.x264', Category::MOVIE_HD],
            [new MovieCategorizer, 'Test.2024.French.1080p.BluRay.x264', Category::MOVIE_FOREIGN],
            [new TvCategorizer, 'Test.S01E02.Deutsch.1080p.HDTV.x264', Category::TV_HD],
            [new TvCategorizer, 'Test.S01E02.French.1080p.HDTV.x264', Category::TV_FOREIGN],
            [new MusicCategorizer, 'Autor.Hörbuch.MP3', Category::MUSIC_AUDIOBOOK],
            [new MusicCategorizer, 'Autor_Hoerspiel_03', Category::MUSIC_AUDIOBOOK],
            [new MusicCategorizer, 'Artist-Album-German-FLAC-2024', Category::MUSIC_LOSSLESS],
            [new BookCategorizer, 'Autor.Titel.German.eBook.epub', Category::BOOKS_EBOOK],
        ] as [$categorizer, $name, $expected]) {
            $result = $categorizer->categorize(new ReleaseContext($name, 1));
            self::assertSame($expected, $result->categoryId, $name.' '.$result->matchedBy);
        }
    }

    public function test_tvdb_maps_and_partial_translations(): void
    {
        $rows = [
            ['language' => 'deu', 'name' => 'Alias', 'isAlias' => true],
            ['language' => 'eng', 'name' => 'The Lake', 'tagline' => 'Night'],
            ['language' => 'deu', 'name' => 'Der See', 'tagline' => ' '],
        ];
        $names = ['deu' => 'Der See', 'eng' => 'The Lake'];
        self::assertSame($names, GermanContent::translations($rows, 'name'));
        self::assertSame($names, GermanContent::translations($names, 'name'));
        self::assertSame(['eng' => 'Night'], GermanContent::translations($rows, 'tagline'));
    }

    public function test_movie_translations_preserve_other_titles_and_fallback_fields(): void
    {
        $type = new ReflectionClass(MovieService::class);
        $service = $type->newInstanceWithoutConstructor();
        $tmdb = $type->getMethod('mapTmdbMovie')->invoke($service, [
            'title' => 'The Lake',
            'translations' => ['translations' => [
                ['iso_639_1' => 'de', 'iso_3166_1' => 'AT', 'data' => ['title' => 'Am See', 'overview' => 'Ein Morgen']],
                ['iso_639_1' => 'de', 'iso_3166_1' => 'DE', 'data' => ['title' => 'Der See', 'overview' => '']],
            ]],
        ]);
        self::assertSame('Der See', $tmdb['german']['title']);
        self::assertSame('Ein Morgen', $tmdb['german']['plot']);
        self::assertContains('The Lake', $tmdb['known_titles']);

        $tvdb = $type->getMethod('mapTvdbMovie')->invoke($service, [
            'name' => 'The Lake',
            'translations' => [
                'nameTranslations' => [['language' => 'deu', 'name' => 'Der See']],
                'overviewTranslations' => [['language' => 'eng', 'overview' => 'A morning']],
            ],
        ]);
        self::assertSame('Der See', $tvdb['title']);
        self::assertSame('A morning', $tvdb['plot']);
        self::assertArrayNotHasKey('plot', $tvdb['german']);
        self::assertContains('The Lake', $tvdb['known_titles']);
    }
}
