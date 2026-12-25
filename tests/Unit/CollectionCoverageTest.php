<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\CollectionCompletion;
use App\Services\Binaries\HeaderParser;
use App\Services\BlacklistService;
use App\Support\SubjectFileCounter;
use PHPUnit\Framework\TestCase;

final class CollectionCoverageTest extends TestCase
{
    public function test_segment_counter_is_independent_of_file_counter(): void
    {
        $parser = new HeaderParser(new class extends BlacklistService
        {
            public function __construct() {}

            public function isBlackListed(array $msg, string $groupName): bool
            {
                return false;
            }
        });
        $base = 'Serie (2/12) "Folge.mkv" yEnc';
        $parsed = $parser->parse([
            ['Number' => 1, 'Subject' => $base.' (37/500)'],
            ['Number' => 2, 'Subject' => $base.' (38/500)'],
            ['Number' => 3, 'Subject' => 'Legacy (1/3)'],
        ], 'test');
        foreach ($parsed['headers'] as $i => $header) {
            [, $name, $part, $total] = $header['matches'];
            if ($i === 2) {
                self::assertSame(['Legacy yEnc', '1', '3'], [$name, $part, $total]);
                continue;
            }
            self::assertSame([$base, (string) (37 + $i), '500'], [$name, $part, $total]);
            self::assertSame(['filenumber' => 2, 'totalfiles' => 12], SubjectFileCounter::parse($name));
        }
        self::assertCount(3, $parsed['headers']);
    }

    public function test_strict_hold_reasons_preserve_complete_sets_only(): void
    {
        foreach ([
            ['missing_parts', 1, [[1, 100, 99]]],
            ['invalid_parts', 1, [[1, 2, 3]]],
            ['missing_files', 2, [[1, 2, 2]]],
            ['file_gap', 2, [[1, 2, 2], [1, 2, 2]]],
            ['volume_gap', 2, [[1, 2, 2, 1], [2, 2, 2, 3]]],
            [null, 2, [[1, 2, 2, 1], [2, 2, 2, 2]]],
            ['no_files', 1, []],
        ] as [$reason, $declared, $rows]) {
            $set = new CollectionCompletion;
            foreach ($rows as $row) {
                $set->add(sprintf('"film.part%02d.rar" yEnc', $row[3] ?? 1), $row[0], $row[1], $row[2]);
            }
            self::assertSame($reason, $set->holdReason($declared, 100));
            self::assertSame($reason === null, $set->eligible($declared, 100));
        }
    }
}
