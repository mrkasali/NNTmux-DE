<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\HeaderParser;
use App\Services\BlacklistService;
use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\PendingHeaderAudit;
use App\Services\YencService;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\YencArticles;

final class PendingHeaderAuditTest extends TestCase
{
    private function audit(): PendingHeaderAudit
    {
        return new PendingHeaderAudit(new HeaderParser(new class extends BlacklistService
        {
            public function isBlackListed(array $msg, string $groupName): bool
            {
                return $msg['From'] === 'blocked';
            }
        }));
    }

    private function index(): GroupMetadataIndex
    {
        $index = new GroupMetadataIndex(new PDO('sqlite::memory:'), new YencService);
        $index->pending([(object) ['messageid' => '<a@test>', 'binaries_id' => 42, 'number' => 100,
            'partnumber' => 1, 'totalparts' => 2, 'currentparts' => 1]]);

        return $index;
    }

    public function test_replay_distinguishes_rules_from_verified_counterless_parts(): void
    {
        $index = $this->index();
        $audit = $this->audit();
        $rows = [];
        foreach (['video yEnc (1/2)', 'opaque', 'video yEnc (2/2)', 'video yEnc (2/2)'] as $i => $subject) {
            $rows[100 + $i] = ['Number' => 100 + $i, 'Subject' => $subject, 'Message-ID' => chr(97 + $i).'@test',
                'From' => $i === 3 ? 'blocked' : 'poster', 'Date' => 1800000000 + 8 * $i];
        }
        $targets = $audit->inspect(100, $rows, $index->slots(42), [], 'alt.binaries.u4e', 5);
        self::assertSame([100, 102, 101], array_keys($targets));
        foreach (['overview_gaps', 'matching_gap', 'matching_gap_blocked', 'subject_rejected', 'within_10s'] as $counter) {
            self::assertSame(1, $audit->stats[$counter]);
        }
        self::assertSame(0, $audit->report($index)['comparable_pairs']);
        $index->record('a@test', 100, false, YencArticles::part('ab', 'film', 4, 1, 1, 2));
        $index->record('b@test', 101, true, YencArticles::part('cd', 'film', 4, 2, 3, 2).' crc32='.hash('crc32b', 'abcd'));
        $index->record('c@test', 102, false, YencArticles::part('cd', 'other', 4, 2, 3, 2));
        self::assertSame(2, $audit->report($index)['comparable_pairs']);
        self::assertSame(1, $audit->report($index)['rejected_same_identity_gap']);
        self::assertSame(0, $audit->report($index)['accepted_same_identity_gap']);
        self::assertSame(1, $index->report()['verified_pending_files']);
    }

    public function test_rotating_anchors_and_missing_or_changed_message_ids(): void
    {
        $index = $this->index();
        $audit = $this->audit();
        self::assertSame(1, $index->distribution()['one_missing']);
        self::assertSame([], $audit->inspect(100, [], $index->slots(42), [], 'u4e', 1));
        self::assertSame([], $audit->inspect(100, [100 => ['Message-ID' => 'x@test']], $index->slots(42), [], 'u4e', 1));
        self::assertSame(1, $audit->stats['anchor_missing']);
        self::assertSame(1, $audit->stats['anchor_changed']);
        $files = [];
        foreach (range(1, 40) as $i) {
            $files[] = (object) ['messageid' => "$i@test", 'binaries_id' => $i, 'number' => $i,
                'partnumber' => 1, 'totalparts' => 3, 'currentparts' => 2];
        }
        $index->pending($files);
        self::assertSame(40, $index->distribution()['count_mismatch']);
        self::assertCount(32, $index->anchors(1, 40));
        $index->advanceAudit(32);
        self::assertSame(33, $index->anchors(1, 40)[0]['binary_id']);
        self::assertSame(200, $index->cursor(200));
    }
}
