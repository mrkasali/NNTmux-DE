<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\SegmentProof;
use App\Services\YencService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\YencArticles;

final class SegmentProofTest extends TestCase
{
    public function test_collection_window(): void
    {
        $a = (object) ['date' => '2025-01-01 01:00:00', 'fromname' => 'abc', 'totalfiles' => 3];
        $b = clone $a;
        $b->date = '2025-01-01 01:15:00';
        SegmentProof::checkCollections([$a, $b], 2);
        $b->date = '2025-01-01 01:15:01';
        $this->expectException(RuntimeException::class);
        SegmentProof::checkCollections([$a, $b], 2);
    }

    public function test_poster_conflict(): void
    {
        $a = (object) ['date' => '2025-01-01 01:00:00', 'fromname' => 'abc', 'totalfiles' => 3];
        $b = clone $a;
        $b->fromname = 'def';
        $this->expectException(RuntimeException::class);
        SegmentProof::checkCollections([$a, $b], 2);
    }

    private static function parts(): array
    {
        return [YencArticles::part('ab', 'de.rar', 4, 1, 1, 2), YencArticles::part('cd', 'de.rar', 4, 2, 3, 2)];
    }

    public function test_unverified_until_matching_checksum(): void
    {
        $proof = new SegmentProof(self::parts(), 2, new YencService);
        $proof->evidence('a.sfv', 'other.rar 00000000');
        self::assertSame([], $proof->sources());
        $proof->evidence('a.sfv', 'de.rar '.hash('crc32b', 'abcd')."\r\n");
        self::assertSame(['SFV'], $proof->sources());
        $this->expectException(RuntimeException::class);
        $proof->evidence('b.sfv', 'de.rar 00000000');
    }

    public function test_par2_descriptor_and_corrupt_packet(): void
    {
        $proof = new SegmentProof(self::parts(), 2, new YencService);
        $tail = md5('abcd', true).pack('P', 4).'de.rar';
        $bytes = str_repeat('a', 16)."PAR 2.0\0FileDesc".md5($tail, true).md5('abcd', true).$tail."\0\0";
        $packet = "PAR2\0PKT".pack('P', strlen($bytes) + 32).md5($bytes, true).$bytes;
        $proof->evidence('x.par2', $packet);
        self::assertSame(['PAR2'], $proof->sources());
        $bare = new SegmentProof(self::parts(), 2, new YencService);
        $raw = preg_replace('/ crc32=\w+$/', '', YencArticles::article($packet));
        self::assertSame('par2', $bare->companion([$raw], 1, new YencService));
        self::assertSame(['PAR2'], $bare->sources());
        $this->expectException(RuntimeException::class);
        $proof->evidence('x.par2', substr($packet, 0, -1).'x');
    }

    public function test_single_part_reference_with_pcrc_and_bom(): void
    {
        $proof = new SegmentProof(self::parts(), 2, new YencService);
        $sfv = "\xef\xbb\xbf\".\\de.rar\" ".strtoupper(hash('crc32b', 'abcd'))."\r";
        $raw = YencArticles::part($sfv, 'index.sfv', strlen($sfv), 1, 1, 1);
        self::assertSame('sfv', $proof->companion([$raw], 1, new YencService));
        self::assertSame(['SFV'], $proof->sources());
        $this->expectException(RuntimeException::class);
        $proof->companion([$raw.' crc32=00000000'], 1, new YencService);
    }

    public function test_unprotected_sfv_cannot_certify(): void
    {
        $proof = new SegmentProof(self::parts(), 2, new YencService);
        $raw = str_replace('fixture file.bin', 'index.sfv', YencArticles::article('de.rar '.hash('crc32b', 'abcd')));
        $this->expectExceptionMessage('reference missing CRC');
        $proof->companion([preg_replace('/ crc32=\w+$/', '', $raw)], 1, new YencService);
    }

    public function test_manifest_checks_exact_target_and_rejects_conflict(): void
    {
        $proof = new SegmentProof(self::parts(), 2, new YencService);
        $proof->evidence('x.md5', md5('abcd').' *other/de.rar');
        self::assertSame([], $proof->sources());
        $proof->evidence('x.md5', md5('abcd').' *de.rar');
        $proof->evidence('x.sha256', hash('sha256', 'abcd').'  ./de.rar');
        self::assertSame(['MD5', 'SHA256'], $proof->sources());
        $this->expectExceptionMessage('conflict-MD5');
        $proof->evidence('x.md5', md5('abcd!').' *de.rar');
    }

    public function test_complete_crc(): void
    {
        $parts = self::parts();
        $parts[1] .= ' crc32='.hash('crc32b', 'abcd');
        self::assertSame(['yEnc'], (new SegmentProof($parts, 2, new YencService))->sources());
    }

    public static function invalid(): iterable
    {
        [$a, $b] = self::parts();
        yield [[$a]];
        yield [[$a, $a]];
        yield [[$a, $b.' crc32=00000000']];
        yield [[$a, str_replace('de.rar', 'fr.rar', $b)]];
        yield [[$a, str_replace('begin=3', 'begin=2', $b)]];
        yield [[$a, str_replace('total=2', 'total=3', $b)]];
        yield [[$a, YencArticles::part('c', 'de.rar', 4, 2, 3, 2)]];
        yield [[$a, preg_replace('/pcrc32=.*/', 'pcrc32=00000000', $b)]];
    }

    #[DataProvider('invalid')]
    public function test_refuses_invalid_sets(array $parts): void
    {
        $this->expectException(RuntimeException::class);
        new SegmentProof($parts, 2, new YencService);
    }
}
