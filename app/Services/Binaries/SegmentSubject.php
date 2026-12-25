<?php

declare(strict_types=1);

namespace App\Services\Binaries;

final class SegmentSubject
{
    /** @return array{string, string, string, string}|null Original, stable subject, part, total */
    public static function parse(string $subject): ?array
    {
        $text = trim($subject);
        if (stripos($text, 'Usenet Index Post') === 0) {
            return null;
        }

        // A file counter can precede the filename. An explicit segment marker
        // takes precedence, including when it is malformed.
        if (preg_match('~\byEnc\s*[\[(]~i', $text)) {
            if (! preg_match('~^(.+?)\byEnc\s*(?|\(\s*(\d+)\s*/\s*(\d+)\s*\)|\[\s*(\d+)\s*/\s*(\d+)\s*\])~i', $text, $m)) {
                return null;
            }
        } elseif (! preg_match('~^(.+)\s+\(\s*(\d+)\s*/\s*(\d+)\s*\)(?:\s+yEnc)?$~iD', $text, $m)) {
            return null;
        }

        $base = rtrim($m[1]);
        $part = (int) $m[2];
        $total = (int) $m[3];
        if ($base === '' || $part < 1 || $part > $total || $total > 4294967295) {
            return null;
        }

        return [$subject, $base.' yEnc', (string) $part, (string) $total];
    }
}
