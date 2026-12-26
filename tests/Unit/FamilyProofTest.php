<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\FamilyProof;
use App\Services\YencService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Fixtures\YencArticles;

final class FamilyProofTest extends TestCase
{
    public function test_missing_slots_and_plausible_lengths_first_without_discarding_alternatives(): void
    {
        $db = new \PDO('sqlite::memory:');
        $db->exec("CREATE TABLE jobs (num INTEGER PRIMARY KEY, mid TEXT, bytes INTEGER, slot INTEGER, status TEXT, attempts INTEGER);
            INSERT INTO jobs VALUES
            (100,'a',400000,1,'anchor',0),(101,'b',400000,2,'match',0),(102,'c',80000,3,'pending',0),
            (103,'d',405000,3,'pending',0),(104,'e',400000,3,'pending',0),(105,'f',400000,2,'pending',0),
            (201,'g',400000,5,'pending',0),(303,'h',30000,261,'pending',0),(202,'i',400000,4,'different',0),
            (108,'j',400000,6,'pending',1)");
        $jobs = FamilyProof::candidates($db, 261 * 400000);
        self::assertSame([103, 303, 201, 104, 102, 105, 108], array_column($jobs, 'num'));
    }

    public function test_parallel_batches_share_one_reservation_and_accept_a_short_final_part(): void
    {
        $budget = new FamilyProof;
        $jobs = [];
        for ($i = 1; $i <= 34; $i++) {
            $jobs[] = ['mid'=>"$i@local", 'slot'=>$i, 'num'=>$i, 'bytes'=>$i === 34 ? 12000 : 2097152];
        }
        $batches = iterator_to_array($budget->batches($jobs, 4));
        self::assertSame([4,4,4,4,4,4,4,4], array_map('count', $batches));
        $reserved = 0;
        foreach (array_merge(...$batches) as $job) {
            [, , $limit, $number] = json_decode($job);
            $reserved += $limit;
        }
        self::assertSame(34, $number);
        self::assertSame($reserved, $budget->used());
        self::assertLessThanOrEqual(67108864, $reserved);
    }

    public function test_complete_file_and_conflicts(): void
    {
        $parts = [];
        $decoder = new YencService;
        $data = '';
        for ($i = 1; $i <= 261; $i++) {
            $data .= $parts[$i] = str_repeat(chr($i % 256), $i === 17 ? 398787 : $i);
        }
        $rows = [];
        $pos = 1;
        foreach ($parts as $slot => $part) {
            $raw = YencArticles::part($part, 'sample.rar', strlen($data), $slot, $pos, 261);
            if ($slot === 261) {
                $raw .= ' crc32='.hash('crc32b', $data);
            }
            $rows[$slot] = FamilyProof::evidence($raw, $slot, $decoder) + ['mid'=>"$slot@local", 'num'=>$slot];
            $pos += strlen($part);
        }
        self::assertCount(261, FamilyProof::verify(array_reverse($rows), 16, '16@local'));
        foreach ([[2, 'begin', 8], [2, 'slot', 1], [1, 'mid', '2@local'], [16, 'mid', 'other@local'],
            [3, 'identity', 'different'], [261, 'whole', null], [2, 'crc', '00000000'], [1, 'whole', '12345678']] as [$slot, $key, $value]) {
            $bad = $rows;
            $bad[$slot][$key] = $value;
            try {
                FamilyProof::verify($bad, 16, '16@local');
                self::fail("Accepted $key");
            } catch (RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        FamilyProof::evidence(str_replace('pcrc32=', 'bad=', $raw), 261, $decoder);
    }

    public function test_budget_reserves_space_for_framing_and_does_not_overrun(): void
    {
        $budget = new FamilyProof;
        self::assertSame(-1, $budget->reserve(2097153));
        for ($i = 0; $i < 32; $i++) {
            self::assertSame(2097152, $budget->reserve(2097152 - 8192));
        }
        self::assertSame(0, $budget->reserve(1));
        self::assertSame(67108864, $budget->used());
    }
}
