<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\TvConflictRepair;
use App\Services\Yenc\TvConflicts;
use PHPUnit\Framework\TestCase;

final class TvConflictsTest extends TestCase
{
    public function test_only_unique_verified_parts_are_eligible(): void
    {
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $row = static fn ($slot, $mid) => ['matches'=>[2=>$slot], 'Message-ID'=>$mid];
        $headers = [$row(1, 'a@x'), $row('01', 'b@x'), $row(2, 'c@x'),
            $row(3, '<c@x>'), $row(1, 'd@x'), $row(5, 'e@x'), $row(4, 'f@x')];
        self::assertSame([4=>$b, 6=>$a], TvConflictRepair::unique(
            $headers, [$a, $a, $a, $b, $b, 'invalid', $a, $a]
        ));
    }

    public function test_events_are_not_files(): void
    {
        [$rows, $stats] = TvConflicts::parse(['6000000002:4:5:2:7','6000000001:4:5:1:7',
            '6000000001:4:5:1:7','bad','5:8:4:6:5','5:9:4:1:4']);
        self::assertSame(['events'=>6,'invalid'=>3,'articles'=>2,'exact_repeats'=>1,
            'binary_ids'=>1,'total_pairs'=>1], $stats);
        self::assertSame([6000000001=>6000000002], TvConflicts::ranges($rows));
        self::assertSame([1=>256,257=>257], TvConflicts::ranges([1=>[],256=>[],257=>[]]));
        self::assertCount(16, TvConflicts::ranges(array_fill_keys(range(1,10000,500), true)));
    }

    public function test_same_slot_with_different_subject_is_not_proof_of_identity(): void
    {
        $record = [4,5,2,7];
        $file = (object) ['name'=>'[3/5] A yEnc','filenumber'=>3,'totalparts'=>5];
        foreach (['[3/5] A yEnc (2/7)'=>'same_subject_different_total',
            '[3/5] B yEnc (2/7)'=>'same_file_number_different_subject',
            '[4/5] B yEnc (2/7)'=>'other_subject',
            '[3/5] A yEnc (3/7)'=>'overview_changed',
            '[3/5] A yEnc (2/5)'=>'overview_changed'] as $subject=>$expected) {
            self::assertSame($expected, TvConflicts::compare($record, $file, $subject));
        }
        self::assertSame('database_changed', TvConflicts::compare($record, null, '[3/5] A yEnc (2/7)'));
    }
}
