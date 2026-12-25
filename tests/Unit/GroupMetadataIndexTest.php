<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\GroupMetadataIndex;
use App\Services\YencService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class GroupMetadataIndexTest extends TestCase
{
    private function index(): GroupMetadataIndex
    {
        $index = new GroupMetadataIndex(new PDO('sqlite::memory:'), new YencService);
        $index->pending([(object) ['messageid' => '<a@test>', 'binaries_id' => 12, 'partnumber' => 1, 'totalparts' => 3]]);

        return $index;
    }

    public function test_parity_deferral_uses_verified_pending_members(): void
    {
        $index = $this->index();
        $index->record('a@test', 1, false, YencArticles::part('abc', 'a.PAR2', 9, 1, 1, 3));
        self::assertSame([hash('sha256', 'a@test')], $index->parityMembers());
        $index->pending([]);
        self::assertSame([], $index->parityMembers());
    }

    public function test_distant_parts_in_any_order_are_verified_once(): void
    {
        $index = $this->index();
        $data = ['abc', random_bytes(10071), random_bytes(256)];
        $size = strlen(implode('', $data));
        $last = YencArticles::part($data[2], 'sample.bin', $size, 3, 10075, 3).' crc32='.hash('crc32b', implode('', $data));
        self::assertSame('valid', $index->record('c@test', 9000000, true, $last));
        self::assertSame('cached', $index->record('c@test', 9000000, true, $last));
        $index->record('a@test', 1, false, YencArticles::part('abc', 'sample.bin', $size, 1, 1, 3));
        self::assertSame(1, $index->report()['partial']);
        $index->record('b@test', 9000, true, YencArticles::part($data[1], 'sample.bin', $size, 2, 4, 3));
        $stats = $index->report();
        self::assertSame(1, $stats['verified_pending_files']);
        self::assertSame(2, $stats['verified_counterless_slots']);
        self::assertSame(3, $stats['cached_articles']);
        $index->pending([
            (object) ['messageid' => '<a@test>', 'binaries_id' => 12, 'partnumber' => 1, 'totalparts' => 3],
            (object) ['messageid' => '<unknown@test>', 'binaries_id' => 12, 'partnumber' => 2, 'totalparts' => 3],
        ]);
        self::assertSame(1, $index->report()['pending_inconclusive']);
        self::assertSame(0, $index->report()['verified_pending_files']);
        $index->pending([]);
        self::assertSame(0, $index->report()['verified_pending_files']);
        $index->record('repeat@test', 10, true, $last);
        self::assertSame(1, $index->report()['conflicts']);
        self::assertSame(0, $index->report()['verified_files']);
    }

    public function test_corrupt_missing_or_conflicting_parts_fail_closed(): void
    {
        foreach (['' => 'coverage_only', ' crc32=00000000' => 'conflicts'] as $suffix => $key) {
            $index = $this->index();
            $index->record('a@test', 10, false, YencArticles::part('ab', 'film', 6, 1, 1, 3));
            $index->record('b@test', 20, true, YencArticles::part('cd', 'film', 6, 2, 3, 3));
            self::assertSame(1, $index->report()['adjacent_hints']);
            $index->record('c@test', 30, true, YencArticles::part('ef', 'film', 6, 3, 5, 3).$suffix);
            self::assertSame(1, $index->report()[$key]);
            self::assertSame(0, $index->report()['verified_pending_files']);
        }
        $index = $this->index();
        self::assertSame('unusable', $index->record('x', 1, true, 'bad'));
        $index->record('a@test', 10, false, YencArticles::part('abc', 'film', 6, 1, 1, 3));
        $index->record('b@test', 20, true, YencArticles::part('cd', 'film', 6, 2, 3, 3));
        self::assertSame(1, $index->report()['conflicts']);
        $index->checkpoint(123);
        self::assertSame(123, $index->cursor(456));
    }

    public function test_daily_reservations_survive_reopening_and_expire_in_utc(): void
    {
        $db = new PDO('sqlite::memory:');
        $index = new GroupMetadataIndex($db, new YencService);
        $db->exec("INSERT INTO daily VALUES('2001-01-01',1000)");
        self::assertSame(0, $index->usedToday());
        $index->charge(1024);
        $index->charge(2048);
        self::assertSame(3072, (new GroupMetadataIndex($db, new YencService))->usedToday());
        $this->expectException(\InvalidArgumentException::class);
        $index->charge(-1);
    }

    public function test_name_priority_requires_a_current_anchor_and_never_confirms_a_file(): void
    {
        $index = $this->index();
        self::assertSame(2, $index->priority('a@test', 'opaque'));
        self::assertSame(0, $index->priority('b@test', '"film.rar"'));
        $index->record('a@test', 10, false, YencArticles::part('ab', 'film.rar', 6, 1, 1, 3));
        self::assertSame(3, $index->priority('b@test', '"film.rar" yEnc'));
        self::assertSame(0, $index->priority('b@test', '"other.rar"'));
        self::assertSame(1, $index->report()['pending_identities']);
        self::assertSame(2, $index->report()['pending_gaps']);
        self::assertSame(0, $index->report()['verified_pending_files']);
        $index->pending([]);
        self::assertSame(0, $index->priority('b@test', '"film.rar"'));
    }
}
