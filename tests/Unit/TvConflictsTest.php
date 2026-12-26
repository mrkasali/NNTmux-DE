<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Yenc\ConflictJournal;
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

    public function test_oldest_cohort_survives_new_events_but_not_eviction_or_conflicting_repeats(): void
    {
        $old = array_map(static fn ($n) => $n.($n <= 23 ? ':1:20:1:23' : ':2:19:2:24'), range(1, 46));
        $new = array_map(static fn ($n) => $n.':3:10:2:12', range(47, 151));
        self::assertSame($old, TvConflicts::originalBatch([...$new, ...$old]));
        self::assertNull(TvConflicts::originalBatch([...$new, ...$new, ...$old]));
        self::assertNull(TvConflicts::originalBatch(['1:1:20:2:23', ...$old]));
        self::assertNull(TvConflicts::originalBatch(array_slice($old, 1)));
        self::assertNull(TvConflicts::originalBatch([...$new, ...array_slice($old, 1)]));
    }

    public function test_replay_does_not_skip_or_overlap_large_article_numbers(): void
    {
        $high = 6000000000;
        $low = $high - 2050;
        $position = $high;
        $seen = [];
        while ($window = ConflictJournal::window($low, $high, $position)) {
            [$from, $to] = $window;
            self::assertSame($position, $to);
            self::assertLessThanOrEqual(1000, $to - $from + 1);
            $seen = [...$seen, ...range($to, $from)];
            $position = $from - 1;
        }
        self::assertSame(range($high, $low), $seen);
        self::assertNull(ConflictJournal::window(0, 5, 5));
        self::assertNull(ConflictJournal::window(1, 5, 6));
    }

    public function test_replay_rejects_duplicate_or_unrelated_overviews(): void
    {
        $row = ['Number'=>'6000000000'];
        self::assertSame([6000000000=>$row], ConflictJournal::overview([$row], 5999999999, 6000000001));
        foreach ([[$row, $row], [['Number'=>100]]] as $bad) {
            try {
                ConflictJournal::overview($bad, 5999999999, 6000000001);
                self::fail('Ambiguous overview accepted');
            } catch (\UnexpectedValueException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_journal_never_counts_deferrals_or_failed_checks_as_repaired(): void
    {
        self::assertSame(['state'=>'pending','attempts'=>1], ConflictJournal::outcome('Prueflimit', 1));
        foreach (['written','already_present','occupied','ambiguous','changed'] as $reason) {
            self::assertSame($reason, ConflictJournal::outcome($reason, 0)['state']);
        }
        self::assertSame('unverified', ConflictJournal::outcome('Nicht eindeutig', 0)['state']);
        self::assertSame('pending', ConflictJournal::outcome('storage_failed', 1)['state']);
        self::assertSame('held', ConflictJournal::outcome('storage_failed', 2)['state']);
    }

    public function test_missing_total_requires_consistent_geometry_and_crc(): void
    {
        $assess = static fn ($raw, $infer = true, $slot = 2) => \App\Services\Yenc\TotalConflict::assess(
            ['From'=>'p','matches'=>['','TV yEnc',$slot,3]], 259, 8, $raw, new \App\Services\YencService, $infer
        );
        $crc = hash('crc32b', 'AA');
        $raw = "=ybegin part=2 line=128 size=5 name=a.rar\r\n=ypart begin=3 end=4\r\nkk\r\n=yend size=2 part=2 pcrc32=$crc\r\n";
        [$key, $reason] = $assess($raw);
        self::assertSame('y_derived', $reason);
        self::assertNotNull($key);
        self::assertSame([$key,'y_exact'], $assess(str_replace('line=', 'total=3 line=', $raw)));
        self::assertSame([null,'y_no_total'], $assess($raw, false));
        $last = "=ybegin part=3 line=128 size=5 name=a.rar\r\n=ypart begin=5 end=5\r\nk\r\n=yend size=1 part=3 pcrc32=".hash('crc32b', 'A')."\r\n";
        self::assertSame([$key,'y_derived'], $assess($last, true, 3));
        foreach ([
            ['line=', 'total=8 line=', 'y_db_total'],
            ['line=', 'total=4 line=', 'y_other_total'],
            ['line=', 'total=? line=', 'y_bad_total'],
            ['part=2', 'part=1', 'y_slot'],
            ['begin=3 end=4', 'begin=2 end=3', 'y_offset'],
            ['size=5', 'size=7', 'y_size_total'],
            ['end=4', 'end=6', 'y_range'],
            ['kk', 'k', 'y_length'],
            ["pcrc32=$crc", '', 'y_no_crc'],
            [$crc, '00000000', 'y_crc'],
            ['=ybegin', 'broken', 'y_frame'],
        ] as [$from, $to, $code]) {
            self::assertSame([null, $code], $assess(str_replace($from, $to, $raw)));
            self::assertSame($code, ConflictJournal::outcome($code, 1)['state']);
        }
    }

    public function test_only_active_video_groups_rotate_with_hdtv_priority(): void
    {
        $order = ConflictJournal::rotation([...ConflictJournal::GROUPS, 'alt.binaries.audio']);
        self::assertCount(7, $order);
        self::assertSame(3, array_count_values($order)[ConflictJournal::HDTV]);
        self::assertSame(ConflictJournal::HDTV, $order[0]);
        self::assertSame([], ConflictJournal::rotation(['alt.binaries.audio']));
        self::assertSame(['alt.binaries.tv.german'], ConflictJournal::rotation(['alt.binaries.tv.german']));
        self::assertSame([ConflictJournal::GROUP, ConflictJournal::GROUP], ConflictJournal::rotation([ConflictJournal::GROUP]));
    }

    public function test_batch_verification_requires_exactly_one_row_and_matching_article(): void
    {
        $headers = [10=>['Number'=>10,'matches'=>[3=>12],'Message-ID'=>'<a@host>'],
            20=>['Number'=>20,'matches'=>[3=>12],'Message-ID'=>'<b@host>']];
        $wanted = ['a'=>[1=>10], 'b'=>[1=>20]];
        $a = (object) ['collectionhash'=>'a','partnumber'=>1,'totalparts'=>12,'number'=>10,'messageid'=>'<a@host>'];
        $b = (object) ['collectionhash'=>'b','partnumber'=>1,'totalparts'=>12,'number'=>20,'messageid'=>'<b@host>'];
        $match = static fn (...$rows) => TvConflictRepair::matchSlots($wanted, $headers, $rows);
        self::assertSame([10=>true,20=>true], $match($a, $b));
        self::assertSame([10=>false], $match($a, $a));
        self::assertSame([], $match());
        foreach (['number'=>20, 'messageid'=>'<b@host>', 'totalparts'=>13] as $property=>$value) {
            $other = clone $a;
            $other->$property = $value;
            self::assertSame([10=>false], $match($other));
        }
    }

    public function test_matching_subject_still_requires_exact_stored_and_incoming_counters(): void
    {
        $file = (object) ['name'=>'Series yEnc', 'filenumber'=>0, 'totalparts'=>9];
        self::assertTrue(ConflictJournal::accepts([1,9,2,7], $file, 'Series yEnc (2/7)'));
        self::assertFalse(ConflictJournal::accepts([1,9,2,7], $file, 'Series yEnc (3/7)'));
        self::assertFalse(ConflictJournal::accepts([1,8,2,7], $file, 'Series yEnc (2/7)'));
        self::assertFalse(ConflictJournal::accepts([1,9,2,7], $file, 'Other yEnc (2/7)'));
    }

    public function test_primary_and_normalized_membership_require_the_same_exact_source(): void
    {
        $file = (object) ['id'=>27, 'groups_id'=>53, 'name'=>'Series yEnc', 'filenumber'=>0,
            'collectionhash'=>'c', 'binaryhash'=>'b', 'totalparts'=>9];
        $status = static fn ($gid, $source, $member = false, $subject = 'Series yEnc (2/7)') =>
            TvConflictRepair::sourceStatus($gid, [27,9,2,7], $source, $subject, 'c', 'b', $member);
        self::assertSame('ok', $status(53, $file));
        self::assertSame('h_wrong_group', $status(273, $file));
        self::assertSame('ok', $status(273, $file, true));
        self::assertSame('h_source_gone', $status(53, null));
        self::assertSame('h_counter', $status(53, $file, true, 'Series yEnc (3/7)'));
        self::assertSame('h_subject', $status(53, $file, true, 'Other yEnc (2/7)'));
        foreach (['id'=>'h_source_gone','collectionhash'=>'h_collection','binaryhash'=>'h_identity','totalparts'=>'h_db_total'] as $field=>$reason) {
            $other = clone $file;
            $other->$field = 99;
            self::assertSame($reason, $status(273, $other, true));
            self::assertSame($reason, ConflictJournal::outcome($reason, 1)['state']);
        }
    }

    public function test_adaptive_ranges_stay_contiguous_and_bounded(): void
    {
        $width = 500;
        $cursor = 6000000000;
        foreach ([100, 110, 1500, 4000, 5000, 9000, 12000] as $i=>$ms) {
            $width = ConflictJournal::nextWidth($width, $ms);
            self::assertSame([1000,2000,2000,1000,500,250,250][$i], $width);
            [$lo, $hi] = ConflictJournal::window(1, 6000000000, $cursor, $width);
            self::assertSame($cursor, $hi);
            self::assertSame($width, $hi - $lo + 1);
            $cursor = $lo - 1;
        }
    }

    public function test_writer_coordination_is_limited_to_the_two_hdtv_groups(): void
    {
        foreach (['alt.binaries.hdtv', 'alt.binaries.hdtv.german'] as $name) {
            self::assertTrue(\App\Services\Binaries\HeaderStorageService::coordinateGroup($name));
        }
        self::assertFalse(\App\Services\Binaries\HeaderStorageService::coordinateGroup('alt.binaries.tv.german'));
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
