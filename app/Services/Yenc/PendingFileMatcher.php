<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\YencService;
use RuntimeException;

/**
 * Read-only evidence for multipart files, scoped to one newsgroup per instance.
 * No payload, filename or poster is retained. A file is not a release.
 */
final class PendingFileMatcher
{
    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    public function __construct(private readonly YencService $decoder) {}

    public function observe(string $raw, string $poster, int $collection, int $storedPart, int $storedTotal): string
    {
        $frame = ArticleFrame::parse($raw);
        if (! $frame || ! $frame->part || trim($poster) === '' || $collection < 1) {
            return 'no_multipart_identity';
        }
        $name = $frame->header['name'];
        if (trim($name) === '' || strlen($name) > 512 || preg_match('~[\x00-\x1f/\\\\]~', $name)
            || preg_match_all('/^=ybegin[ \t]/im', $raw) !== 1 || preg_match_all('/^=yend[ \t]/im', $raw) !== 1) {
            return 'ambiguous_frame';
        }
        try {
            // Strict decoder checks pcrc32, byte length, part numbers and offsets.
            $bytes = $this->decoder->decode($raw);
        } catch (RuntimeException) {
            return 'invalid_range_or_crc';
        }
        if (! is_string($bytes)) {
            return 'invalid_range_or_crc';
        }

        $size = (int) $frame->header['size'];
        $part = (int) $frame->header['part'];
        $total = isset($frame->header['total']) ? (int) $frame->header['total'] : null;
        $first = (int) $frame->part['begin'];
        $last = (int) $frame->part['end'];
        $crc = strtolower($frame->trailer['crc32'] ?? '');
        $key = hash('sha256', $poster."\0".$name."\0".$size);
        $this->files[$key] ??= [
            'ranges' => [], 'total' => null, 'size' => $size, 'conflict' => false,
            'digest' => hash_init('crc32b'), 'crc' => '', 'collections' => [],
        ];
        $file = &$this->files[$key];
        $file['collections'][$collection] = true;
        if (isset($file['ranges'][$part]) || ($part === 1) !== ($first === 1)
            || ($total !== null && ($total !== $storedTotal || ($part === $total) !== ($last === $size)))
            || $part !== $storedPart || $storedTotal < 2 || $part > $storedTotal
            || ($file['total'] !== null && $storedTotal !== $file['total'])
            || ($crc !== '' && (! preg_match('/^[a-f0-9]{8}$/D', $crc) || ($file['crc'] !== '' && $file['crc'] !== $crc)))) {
            $file['conflict'] = true;

            return 'conflicting_segment';
        }

        $file['total'] = $storedTotal;
        $file['ranges'][$part] = [$first, $last, $collection];
        if ($crc !== '') {
            $file['crc'] = $crc;
        }
        // Never buffer file contents to compensate for reordered articles.
        if ($part !== count($file['ranges'])) {
            $file['digest'] = null;
        }
        if ($file['digest'] !== null) {
            hash_update($file['digest'], $bytes);
        }

        return $total === null ? 'valid_without_yenc_total' : 'valid_segment';
    }

    /** @return array<string,int> */
    public function report(): array
    {
        $counts = ['conflict' => 0, 'isolated' => 0, 'partial' => 0, 'coverage_only' => 0,
            'crc_verified_files' => 0, 'collections_in_verified_files' => 0,
            'files_with_adjacent_parts_across_collections' => 0];
        $verified = [];
        foreach ($this->files as $file) {
            $status = $this->classify($file);
            $counts[$status]++;
            if ($status !== 'conflict') {
                foreach ($file['ranges'] as $part => [, , $collection]) {
                    $next = $file['ranges'][$part + 1] ?? null;
                    if ($next !== null && $next[2] !== $collection) {
                        $counts['files_with_adjacent_parts_across_collections']++;
                        break;
                    }
                }
            }
            if ($status === 'crc_verified_files') {
                $verified += $file['collections'];
            }
        }
        $counts['collections_in_verified_files'] = count($verified);

        return $counts;
    }

    /** @param array<string,mixed> $file */
    private function classify(array $file): string
    {
        if ($file['conflict']) {
            return 'conflict';
        }
        $ranges = $file['ranges'];
        ksort($ranges, SORT_NUMERIC);
        $previous = $end = 0;
        foreach ($ranges as $part => [$first, $last]) {
            if ($first <= $end || ($part === $previous + 1 && $first !== $end + 1)
                || ($part === $file['total']) !== ($last === $file['size'])) {
                return 'conflict';
            }
            $previous = $part;
            $end = $last;
        }
        if (count($ranges) < $file['total']) {
            return count($ranges) === 1 ? 'isolated' : 'partial';
        }
        if ($file['crc'] === '' || $file['digest'] === null) {
            return 'coverage_only';
        }

        return hash_final(hash_copy($file['digest'])) === $file['crc'] ? 'crc_verified_files' : 'conflict';
    }
}
