<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Services\Yenc\ArticleFrame;
use App\Services\Yenc\RepairBatch;
use App\Services\YencService;

/** NZB naming patterns select candidates only. Never change subject, file or part identity. */
final class UploadHints
{
    public const LIMIT = 4194304;
    private const SHORT = 'tvs-tbbt-(?:dd20|dd51)(?:-ded)?-dl-18p-bd-x264-\d{3,4}(?:-rp)?';
    private const RANDOM = '\[1/[1-9]\d?\] - "[a-zA-Z0-9]{22}" yEnc +([1-9]\d{7,11})';
    private int $reserved = 0;
    private array $checked = [];
    public array $stats = ['hint_candidates' => 0, 'hint_bytes' => 0, 'hint_verified' => 0, 'hint_limited' => 0,
        'hint_unavailable' => 0];

    public static function possible(string $subject): bool
    {
        return preg_match('~^(?:'.self::SHORT.'\.mkv |'.self::RANDOM.' |The\.Big\.Bang\.Theory\.S\d+E\d+.*\.par2 )~iD', $subject) === 1;
    }

    public static function parity(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $subject = $row['matches'][1];
            if (preg_match('~^The\.Big\.Bang\.Theory\.S\d+E\d+.*\.par2 yEnc$~iD', $subject)) {
                $result[$row['From'] ?? ''][$subject] = WantedHistory::timestamp($row['Date'] ?? null);
            }
        }

        return $result;
    }

    /** One bounded probe per file in this run. A negative result is never a release. */
    public function identify(array $row, array $parity, string $group, WantedTitles $matcher, callable $fetch): ?string
    {
        [$subject, $stable, $slot, $total] = $row['matches'];
        $poster = $row['From'] ?? '';
        $date = WantedHistory::timestamp($row['Date'] ?? null);
        if ($poster === '' || ! $date || (int) $total < 2 || (int) $slot !== 1) {
            return null;
        }
        $title = $file = $size = null;
        if (preg_match('~^('.self::SHORT.')\.mkv yEnc$~iD', $stable, $m)) {
            $nearby = array_keys(array_filter($parity[$poster] ?? [], static fn ($at) => abs($at - $date) <= 120));
            $title = EpisodeGaps::parityTitle($m[1], $nearby);
            if ($title === null || $matcher->candidate($group, $title) === null) {
                return null;
            }
            $file = $m[1].'.mkv';
        } elseif (preg_match('~^'.self::RANDOM.' \(\d+/\d+\)$~D', $subject, $m)) {
            $size = (int) $m[1];
        } else {
            return null;
        }
        $id = trim($row['Message-ID'] ?? '');
        if ($id === '' || isset($this->checked[$id])) {
            return null;
        }
        $this->checked[$id] = true;
        $this->stats['hint_candidates']++;
        if ($this->reserved + self::LIMIT > intdiv(RepairBatch::BYTES, 4)
            || (int) $row['Bytes'] > self::LIMIT - 8192) {
            $this->stats['hint_limited']++;

            return null;
        }
        $this->reserved += self::LIMIT;
        $this->stats['hint_bytes'] = $this->reserved;
        try {
            $body = $fetch($id, self::LIMIT);
        } catch (\RuntimeException | \LengthException) {
            $body = null;
        }
        if ($body === null) {
            $this->stats['hint_unavailable']++;

            return null;
        }
        if (! is_string($body) || strlen($body) > self::LIMIT || ! ($frame = ArticleFrame::parse($body))
            || preg_match_all('/^=ybegin[ \t]/im', $body) !== 1 || preg_match_all('/^=yend[ \t]/im', $body) !== 1
            || (int) ($frame->header['part'] ?? 0) !== 1 || (int) ($frame->header['total'] ?? 0) !== (int) $total
            || (int) ($frame->part['begin'] ?? 0) !== 1 || (int) ($frame->header['size'] ?? 0) < 104857600
            || (int) ($frame->part['end'] ?? 0) >= (int) $frame->header['size']
            || ($size !== null && $size !== (int) $frame->header['size'])) {
            return null;
        }
        $name = $frame->header['name'] ?? '';
        if (($file !== null && $file !== $name) || ! preg_match('~^[\pL\pN ._()+&\x27\[\]-]{1,240}\.mkv$~iuD', $name)) {
            return null;
        }
        try {
            if (! (new YencService)->decode($body)) {
                return null;
            }
        } catch (\RuntimeException) {
            return null;
        }
        $title ??= $name;
        if ($matcher->candidate($group, $title) === null) {
            return null;
        }
        $this->stats['hint_verified']++;

        return $title;
    }
}
