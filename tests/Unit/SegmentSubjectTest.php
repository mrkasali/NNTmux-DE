<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\SegmentSubject;
use App\Support\SubjectFileCounter;
use PHPUnit\Framework\TestCase;

final class SegmentSubjectTest extends TestCase
{
    public function test_variants_keep_one_file_identity(): void
    {
        $base = 'Serie (2/12) "Folge.mkv"';
        foreach ([' yEnc (37/500)', ' YENC[037 / 0500]', ' (37/500)', ' ( 37 / 500 ) yEnc', ' yEnc (37/500) 123 bytes'] as $suffix) {
            $subject = $base.$suffix;
            $result = SegmentSubject::parse($subject);
            self::assertSame([$subject, $base.' yEnc', '37', '500'], $result);
            self::assertSame(['filenumber' => 2, 'totalfiles' => 12], SubjectFileCounter::parse($result[1]));
        }
    }

    public function test_ambiguous_or_impossible_counters_are_not_used_as_parts(): void
    {
        foreach (['', 'opaque', 'Film [1/2]', 'Film (1/2) "file.mkv" yEnc', 'Film (1/2) yEnc [3/2]',
            'Film yEnc (1/4]', 'Film yEnc (0/2)', 'Film (1/0)', 'Film (1/4294967296)',
            '  Usenet Index Post x yEnc (1/1)', 'Film (2/4) "file.mkv"'] as $subject) {
            self::assertNull(SegmentSubject::parse($subject), $subject);
        }
    }
}
