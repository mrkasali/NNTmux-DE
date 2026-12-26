<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\TvConflicts;
use PHPUnit\Framework\TestCase;

final class TvConflictsTest extends TestCase
{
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
