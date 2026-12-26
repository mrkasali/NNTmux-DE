<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\SegmentSubject;
use App\Services\Binaries\UploadHints;
use App\Services\Binaries\WantedTitles;
use App\Services\Yenc\RepairBatch;
use PHPUnit\Framework\TestCase;

final class UploadHintsTest extends TestCase
{
    private const RANDOM = '[1/6] - "abcdefghijklmnopqrstuv" yEnc  968505024 (1/271)';
    private const SHORT = 'tvs-tbbt-dd20-dl-18p-bd-x264-301.mkv';
    private const TITLE = 'The.Big.Bang.Theory.S03E01.Test.German.DD20.DL.1080p.BD.x264-TVS';

    private function body(string $file): string
    {
        $crc = hash('crc32b', 'ABC');

        return "=ybegin part=1 total=271 line=128 size=968505024 name=$file\r\n=ypart begin=1 end=3\r\nklm\r\n=yend size=3 part=1 pcrc32=$crc\r\n";
    }

    private function row(string $raw): array
    {
        return ['matches' => SegmentSubject::parse($raw), 'From' => 'example', 'Date' => 1700000000,
            'Bytes' => 500000, 'Message-ID' => 'example@test.invalid'];
    }

    private function match(array $row, string $body, array $parity = [], ?UploadHints $hints = null): ?string
    {
        $matcher = new WantedTitles(['gap' => ['type' => 'tv', 'titles' => ['The Big Bang Theory'], 'season' => 3, 'episode' => 1]]);

        return ($hints ?? new UploadHints)->identify($row, $parity, 'alt.binaries.demo', $matcher, static fn () => $body);
    }

    public function test_random_names_require_valid_crc_size_and_exact_german_episode(): void
    {
        self::assertTrue(UploadHints::possible(self::RANDOM));
        $row = $this->row(self::RANDOM);
        $name = self::TITLE.'.mkv';
        $body = $this->body($name);
        self::assertSame($name, $this->match($row, $body));
        self::assertNull($this->match($row, $body.$body));
        foreach (['klm' => 'xyz', 'German' => 'English', 'S03E01' => 'S03E02', '968505024' => '968505025',
            'total=271' => 'total=270', '.mkv' => '.mp3', 'Test' => 'Password'] as $old => $new) {
            self::assertNull($this->match($row, str_replace((string) $old, $new, $body)));
        }
    }

    public function test_short_name_needs_exact_parity_poster_time_and_yenc_name(): void
    {
        $row = $this->row(self::SHORT.' yEnc (1/271)');
        $par = $this->row(self::TITLE.'.par2 yEnc (1/1)');
        $body = $this->body(self::SHORT);
        self::assertSame(self::TITLE, $this->match($row, $body, UploadHints::parity([$par])));
        self::assertNull($this->match($row, $body));
        self::assertNull($this->match($row, $body, UploadHints::parity([['From' => 'other'] + $par])));
        self::assertNull($this->match($row, $body, UploadHints::parity([['Date' => 1700000121] + $par])));
        self::assertNull($this->match($row, str_replace('301', '302', $body), UploadHints::parity([$par])));
    }

    public function test_four_workers_never_reserve_more_than_one_pass_even_on_failure(): void
    {
        $hints = new UploadHints;
        for ($i = 0; $i < 10; $i++) {
            $this->match(['Message-ID' => $i.'@test.invalid'] + $this->row(self::RANDOM), '', [], $hints);
        }
        self::assertSame(RepairBatch::BYTES, 4 * $hints->stats['hint_bytes']);
        self::assertSame(6, $hints->stats['hint_limited']);
    }
}
