<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\ParityEvidence;
use App\Services\Yenc\UploadSearch;
use App\Services\YencService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class UploadSearchTest extends TestCase
{
    public function test_message_families_require_a_stable_token_and_domain(): void
    {
        $key = UploadSearch::family('<series-001@host>');
        self::assertNotNull($key);
        self::assertSame($key, UploadSearch::family('series-2@HOST'));
        self::assertNotSame($key, UploadSearch::family('series-2@elsewhere'));
        self::assertNull(UploadSearch::family('1234@host'));
        self::assertNull(UploadSearch::family('random@host'));
    }

    public function test_gap_estimates_cover_reverse_order_and_missing_evidence(): void
    {
        $rows = [['slot' => 1, 'num' => 700], ['slot' => 2, 'num' => 400]];
        self::assertSame(100, UploadSearch::predict($rows, 3));
        self::assertNull(UploadSearch::predict([$rows[0]], 2));
        $rows[1]['slot'] = 3;
        self::assertSame(550, UploadSearch::predict($rows, 2));
    }

    private function packet(string $set, string $type, string $data): string
    {
        $tail = $set."PAR 2.0\0".str_pad($type, 8, "\0").$data;

        return "PAR2\0PKT".pack('P', strlen($tail) + 32).md5($tail, true).$tail;
    }

    public function test_parity_counts_only_distinct_intact_slices_and_flags_split_ownership(): void
    {
        $db = new PDO('sqlite::memory:');
        $decoder = new YencService;
        $index = new GroupMetadataIndex($db, $decoder);
        $par = new ParityEvidence($db, $decoder);
        $index->pending([(object) ['messageid' => 'a@x', 'binaries_id' => 1, 'partnumber' => 1, 'totalparts' => 2, 'number' => 100],
            (object) ['messageid' => 'b@x', 'binaries_id' => 2, 'partnumber' => 2, 'totalparts' => 2, 'number' => 200]]);
        $index->record('a@x', 100, false, YencArticles::part('abcd', 'film', 12, 1, 1, 2));
        $index->record('b@x', 200, false, YencArticles::part('efghijkl', 'film', 12, 2, 5, 2));
        $anchors = $index->almostComplete(1, 150);
        $desc = md5('abcdefghijkl', true).pack('P', 12).'film';
        $id = md5($desc, true);
        $main = pack('PV', 4, 1).$id;
        $set = md5($main, true);
        $data = $this->packet($set, 'Main', $main).$this->packet($set, 'FileDesc', $id.md5('abcdefghijkl', true).$desc);
        $block = $this->packet($set, 'RecvSlic', pack('V', 1).'test');
        $bad = $this->packet($set, 'RecvSlic', pack('V', 2).'more');
        $bad[16] = ~$bad[16];
        $par->observe('par@x', YencArticles::article($data.$block.$block.$bad));
        $stats = $par->report($anchors);
        self::assertSame(1, $stats['split_owner_hints']);
        self::assertSame(1, $stats['protected_hints']);
        self::assertSame(1, $stats['recovery_blocks']);
        self::assertSame(0, $stats['enough_for_gap_only']);
        $par->observe('vol@x', YencArticles::article($this->packet($set, 'RecvSlic', pack('V', 2).'more')));
        self::assertSame(1, $par->report($anchors)['enough_for_gap_only']);
        self::assertTrue($par->seen('vol@x'));
        self::assertSame(0, $index->report()['one_gap_crc_verified']);
    }
}
