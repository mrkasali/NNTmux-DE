<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\SegmentSubject;
use App\Services\YencService;

/** Evidence for one pending binary with exactly one stored part. Never writes to ingestion. */
final class SkippedSegmentProbe
{
    public function __construct(private readonly YencService $decoder) {}

    public static function noCounter(string $subject): bool
    {
        $subject = trim($subject);

        return $subject !== '' && stripos($subject, 'Usenet Index Post') !== 0
            && SegmentSubject::parse($subject) === null
            && ! preg_match('~[\[(]\s*\d+\s*/\s*\d+~', $subject);
    }

    /**
     * Caller verifies the anchor Message-ID, group, poster and absence of candidate IDs locally.
     * @param array<string,string> $candidates raw BODY by unique Message-ID
     * @return array<string,int>
     */
    public function compare(string $anchor, int $part, int $total, array $candidates): array
    {
        $ref = ArticleFrame::parse($anchor);
        if (! $ref || ! $ref->part || (int) ($ref->header['part'] ?? 0) !== $part
            || (int) ($ref->header['total'] ?? 0) !== $total) {
            return ['invalid_anchor' => 1];
        }
        $rows = [[$part, $anchor, true]];
        $stats = ['other_file' => 0, 'no_multipart' => 0, 'invalid' => 0, 'validated_candidates' => 0];
        foreach ($candidates as $body) {
            $frame = ArticleFrame::parse($body);
            if (! $frame || ! $frame->part) {
                $stats['no_multipart']++;
                continue;
            }
            if ($frame->header['name'] !== $ref->header['name']
                || (int) $frame->header['size'] !== (int) $ref->header['size']) {
                $stats['other_file']++;
                continue;
            }
            if (! isset($frame->header['total'], $frame->header['part'])) {
                $stats['invalid']++;
                continue;
            }
            $rows[] = [(int) $frame->header['part'], $body, false];
        }

        // Reading in byte order allows the strict matcher to check the whole-file CRC.
        usort($rows, static fn ($a, $b) => $a[0] <=> $b[0] ?: $b[2] <=> $a[2]);
        $matcher = new PendingFileMatcher($this->decoder);
        $adjacent = 0;
        foreach ($rows as [$slot, $body, $isAnchor]) {
            $result = $matcher->observe($body, 'same-poster', 1, $slot, $total);
            if ($result !== 'valid_segment') {
                if ($isAnchor) {
                    return ['invalid_anchor' => 1];
                }
                $stats['invalid']++;
                continue;
            }
            if (! $isAnchor) {
                $stats['validated_candidates']++;
                $adjacent += (int) (abs($part - $slot) === 1);
            }
        }
        $report = $matcher->report();
        if ($report['conflict'] || $stats['invalid']) {
            return $stats + ['ambiguous_anchor' => 1];
        }

        return $stats + [
            'anchors_checked' => 1,
            'anchors_with_adjacent_match' => (int) ($adjacent > 0),
            'adjacent_missing_slots' => $adjacent,
            'coverage_without_file_crc' => $report['coverage_only'],
            'crc_verified_files' => $report['crc_verified_files'],
        ];
    }
}
