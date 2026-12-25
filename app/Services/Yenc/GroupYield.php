<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Search\Support\ReleaseIndexProjection;
use App\Support\GermanVideo;
use App\Support\VideoFilterStats;
use Illuminate\Support\Facades\DB;

final class GroupYield
{
    /** Stable order within tiers, with no change to the allocation per group. */
    public static function prioritize(array $groups): array
    {
        $tier = static function ($row): int {
            $name = is_string($row) ? $row : ($row->name ?? $row->groupname);

            return match ($name) {
                'alt.binaries.hdtv.german', 'alt.binaries.barbarella', 'alt.binaries.illuminaten' => 0,
                'alt.binaries.u4e' => 2,
                default => 1,
            };
        };
        usort($groups, static fn ($a, $b) => $tier($a) <=> $tier($b));

        return $groups;
    }

    /** Seven UTC calendar days including today. Count retained releases once by primary group. */
    public static function collect(): array
    {
        $names = DB::table('usenet_groups')->where('active', 1)->orWhere('backfill', 1)->pluck('name', 'id')->all();
        $since = gmdate('Y-m-d 00:00:00', time() - 6 * 86400);
        $rows = ReleaseIndexProjection::query()->where('r.adddate', '>=', $since)
            ->whereIn('r.groups_id', array_keys($names))->lazyById(250, 'r.id', 'id');

        return self::summarize($names, $rows, VideoFilterStats::report(7));
    }

    public static function summarize(array $names, iterable $rows, ?array $counts): array
    {
        $groups = [];
        foreach ($names as $id => $name) {
            $groups[$id] = ['name' => $name, 'films' => 0, 'series' => 0, 'audio_de' => 0, 'rejected' => 0,
                'headers' => $counts['Artikelnummern'][$id]['Im Abruf enthalten'] ?? null,
                'decisions' => isset($counts['Aufnahme'][$id]) ? array_sum($counts['Aufnahme'][$id]) : null,
                'accepted' => $counts['Aufnahme'][$id]['Aufgenommen'] ?? 0];
        }
        $last = null;
        foreach ($rows as $record) {
            $row = (array) $record;
            $id = $row['groups_id'];
            if (! isset($groups[$id]) || $last === $row['id']) {
                continue;
            }
            $last = $row['id'];
            if (! GermanVideo::acceptsDocument($row)) {
                $groups[$id]['rejected']++;
                continue;
            }
            $groups[$id][$row['categories_id'] < 3000 ? 'films' : 'series']++;
            if (preg_match('~\b(?:de|ger|deu|german|deutsch)\b~i', $row['media_audio_language'] ?? '')) {
                $groups[$id]['audio_de']++;
            }
        }
        foreach ($groups as $id => $row) {
            $groups[$id]['per_million'] = $row['headers']
                ? round(($row['films'] + $row['series']) * 1000000 / $row['headers'], 2) : null;
            $groups[$id]['accept_pct'] = $row['decisions']
                ? round(100 * $row['accepted'] / $row['decisions'], 2) : null;
            if ($row['decisions'] === null) {
                $groups[$id]['accepted'] = null;
            }
        }
        usort($groups, static fn ($a, $b) => ($b['films'] + $b['series']) <=> ($a['films'] + $a['series']));

        return $groups;
    }
}
