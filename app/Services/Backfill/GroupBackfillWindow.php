<?php

declare(strict_types=1);

namespace App\Services\Backfill;

/** Keep the per-group day target even when the worker is given an article budget. */
final class GroupBackfillWindow
{
    public static function needsHistory(int $days, mixed $oldest, int $now): bool
    {
        if ($days <= 0) {
            return false;
        }
        $time = is_numeric($oldest) ? (int) $oldest : strtotime((string) $oldest);

        return ! $time || $time > $now - 86400 * $days;
    }

    /** @param list<string> $names
     *  @return array<string,int>
     */
    public static function distribute(array $names, int $budget): array
    {
        if (! $names || $budget < 1) {
            return [];
        }

        $share = intdiv($budget, count($names));
        $extra = $budget % count($names);
        $result = [];
        foreach ($names as $i => $name) {
            $limit = $share + (int) ($i < $extra);
            if ($limit > 0) {
                $result[$name] = $limit;
            }
        }

        return $result;
    }
}
