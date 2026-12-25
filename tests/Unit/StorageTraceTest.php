<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\HeaderParser;
use App\Services\BlacklistService;
use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\StorageTrace;
use App\Services\YencService;
use PDO;
use PHPUnit\Framework\TestCase;

final class StorageTraceTest extends TestCase
{
    public function test_replay_deduplicates_overlapping_windows_and_separates_causes(): void
    {
        $trace = new StorageTrace(new HeaderParser(new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return false;
            }
        }));
        $rows = [];
        foreach (['local', 'other', 'same', 'repair', 'missing', str_repeat('x', 260)] as $n => $id) {
            $rows[] = ['Number' => $n, 'Message-ID' => "<$id@test>", 'Subject' => 'example yEnc (1/3)'];
        }
        foreach ([1, 2] as $i) {
            $trace->observe($rows, ['local@test' => true], 'u4e');
        }
        $result = $trace->classify(['other@test' => [2 => true], 'same@test' => [1 => true]], [3 => 0], 1);
        self::assertSame(10, $result['observations']);
        self::assertSame(5, $result['unique']);
        self::assertSame(5, $result['local_slot_hint']);
        foreach (['other_group', 'same_group', 'repair_queue', 'unexplained', 'invalid_part'] as $key) {
            self::assertSame(1, $result[$key]);
        }
    }

    public function test_stripes_cover_a_fixed_interval_once(): void
    {
        $all = [];
        for ($offset = 0; $ranges = StorageTrace::ranges(101, 20011, $offset); $offset += 512) {
            foreach ($ranges as [$start, $end]) {
                self::assertLessThanOrEqual(512, $end - $start + 1);
                array_push($all, ...range($start, $end));
            }
        }
        sort($all);
        self::assertSame(range(101, 20011), $all);
    }

    public function test_only_valid_single_gaps_are_selected_and_replay_stays_pinned(): void
    {
        $index = new GroupMetadataIndex(new PDO('sqlite::memory:'), new YencService);
        $parts = [];
        foreach ([[1, 3], [1, 2], [2, 3], [2], [1, 1], [1, 4]] as $id => $slots) {
            foreach ($slots as $slot) {
                $parts[] = (object) ['binaries_id' => $id + 1, 'messageid' => "$id-$slot@test",
                    'number' => 100 + 10 * $id + $slot, 'partnumber' => $slot, 'totalparts' => 3];
            }
        }
        $index->pending($parts);
        self::assertSame([2, 2, 3, 1], array_column($index->almostComplete(1, 999), 'gap'));
        $index->advanceAudit(2);
        self::assertCount(2, $index->replayAnchors(1, 999));
        $index->advanceAudit(4);
        self::assertCount(2, $index->replayAnchors(1, 999));
    }
}
