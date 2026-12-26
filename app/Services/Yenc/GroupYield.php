<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Enums\CollectionFileCheckStatus;
use App\Models\Category;
use App\Services\Binaries\CollectionCompletion;
use App\Services\Search\Support\ReleaseIndexProjection;
use App\Support\GermanVideo;
use App\Support\VideoFilterStats;
use Illuminate\Support\Facades\DB;

final class GroupYield
{
    /** Small installations can query just the configured groups. A failed
     * GROUP response falls back to the full catalog, never a partial snapshot. */
    public static function activeRanges(object $client, array $names): ?array
    {
        if (! $names || count($names) > 32) {
            return null;
        }
        $rows = [];
        foreach ($names as $name) {
            if (! preg_match('/\A[a-z0-9._+-]+\z/i', $name)) {
                return null;
            }
            try {
                $row = $client->selectGroup($name);
            } catch (\Exception) {
                return null;
            }
            if (! is_array($row) || ! isset($row['first'], $row['last'])
                || ! ctype_digit((string) $row['first']) || ! ctype_digit((string) $row['last'])
                || (isset($row['group']) && $row['group'] !== $name)) {
                return null;
            }
            $rows[] = ['name' => $name, 'first_record' => (int) $row['first'], 'last_record' => (int) $row['last']];
        }

        return $rows;
    }

    /** Both runners must derive their shares from the same configured values.
     * Only spend spare connections. Preserve explicit operator settings. */
    public static function workerPlan(int $headers, int $backfill, int $connections): array
    {
        $headers = max(1, $headers);
        $backfill = max(1, $backfill);
        $spare = max(0, $connections - $headers - $backfill - 1);
        // Grow both pools, starting with the live feed. One job per backfill group.
        foreach (['headers', 'headers', 'backfill', 'headers', 'backfill', 'headers', 'backfill'] as $pool) {
            if ($spare === 0) {
                break;
            }
            if ($pool === 'headers' && $headers < 5) {
                $headers++;
                $spare--;
            } elseif ($pool === 'backfill' && $backfill < 4) {
                $backfill++;
                $spare--;
            }
        }

        // On larger accounts overlap network waits without increasing backfill
        // writers. Keep the existing operator settings as a lower bound.
        if ($connections >= 16) {
            $headers += min($spare, max(0, 8 - $headers));
        }

        return ['headers' => $headers, 'backfill' => $backfill];
    }

    public static function headerWorkers(int $current, int $backfill, int $connections): int
    {
        return self::workerPlan($current, $backfill, $connections)['headers'];
    }

    /** Read-only. Include file-only matches, without logging headers or poster identities. */
    public static function seriesReport(): iterable
    {
        foreach (['Family Guy' => 'family[ ._-]*guy', 'One Piece' => 'one[ ._-]*piece'] as $name => $pattern) {
            $pattern = '(^|[^a-z0-9])'.$pattern.'([^a-z0-9]|$)';
            $categories = DB::table('releases')->whereRaw('(LOWER(searchname) REGEXP ? OR LOWER(name) REGEXP ?)', [$pattern, $pattern])
                ->selectRaw('categories_id, count(*) as n')->groupBy('categories_id')->pluck('n', 'categories_id')->all();
            $ids = DB::table('collections')->whereNull('releases_id')->whereRaw('LOWER(subject) REGEXP ?', [$pattern])->select('id')
                ->union(DB::table('binaries as b')->join('collections as c', 'c.id', '=', 'b.collections_id')
                    ->whereNull('c.releases_id')->whereRaw('LOWER(b.name) REGEXP ?', [$pattern])->select('c.id'))
                ->orderByDesc('id')->limit(51)->get()->pluck('id');
            yield ['series' => $name, 'categories' => $categories, 'pending_sample' => min(50, $ids->count()), 'more' => $ids->count() > 50];
            $rows = DB::table('collections as c')->join('usenet_groups as g', 'g.id', '=', 'c.groups_id')
                ->whereIn('c.id', $ids->take(50))->whereNull('c.releases_id')
                ->get(['c.id', 'c.subject', 'c.totalfiles', 'c.filecheck', 'g.name as group_name']);
            foreach ($rows as $row) {
                $files = DB::table('binaries')->where('collections_id', $row->id)
                    ->select(['name', 'totalparts', 'currentparts', 'filenumber', 'partsize'])->cursor();
                yield ['series' => $name, 'id' => $row->id, 'group' => $row->group_name,
                    'stage' => CollectionFileCheckStatus::tryFrom((int) $row->filecheck)?->name ?? $row->filecheck]
                    + self::seriesEvidence((string) $row->subject, (int) $row->totalfiles, $files);
            }
        }
    }

    /** Classification hints only. These must never promote a collection to a release. */
    public static function seriesEvidence(string $subject, int $declared, iterable $files): array
    {
        $coverage = new CollectionCompletion;
        $count = $bytes = 0;
        $hints = [];
        foreach ($files as $file) {
            $title = (string) $file->name;
            $coverage->add($title, (int) $file->filenumber, (int) $file->totalparts, (int) $file->currentparts);
            $count++;
            if (! GermanVideo::auxiliary($title)) {
                $bytes += (int) $file->partsize;
                $category = GermanVideo::seriesCategory(Category::TV_OTHER, $title, '');
                $reason = GermanVideo::titleDecision($category, $title, '');
                $hints[$reason] = ($hints[$reason] ?? 0) + 1;
            }
        }
        $category = GermanVideo::seriesCategory(Category::TV_OTHER, $subject, '');

        return ['files' => $count, 'declared' => $declared, 'received' => $coverage->received, 'expected' => $coverage->expected,
            'hold' => $coverage->holdReason($declared, 100, $subject), 'payload_bytes' => $bytes,
            'subject_hint' => GermanVideo::titleDecision($category, $subject, ''), 'file_hints' => $hints];
    }

    /** Prefer free groups over a third simultaneous range. Limit competing
     * HDTV writers even when it is the only group with pending ranges. */
    public static function nextRange(array $queue, array $owners, array $running, int $pool = 2): int|string|null
    {
        $active = [];
        foreach ($running as $id => $_) {
            if (isset($owners[$id])) {
                $group = $owners[$id];
                $active[$group] = ($active[$group] ?? 0) + 1;
            }
        }
        $fallback = $hdtv = null;
        foreach ($queue as $id => $_) {
            $group = $owners[$id] ?? null;
            if ($group === null || ($active[$group] ?? 0) < 2) {
                return $id;
            }
            if ($group !== 'alt.binaries.hdtv.german') {
                $fallback ??= $id;
            } elseif ($active[$group] < min(4, intdiv($pool, 2))) {
                $hdtv ??= $id;
            }
        }

        return $hdtv ?? $fallback;
    }

    /** Preserve job IDs and order within a group, but start each group's first
     * job before dispatching the second range of a busy group.
     * @param array<int,string> $jobs
     * @param array<int,string> $owners
     * @return array<int,string>
     */
    public static function interleave(array $jobs, array $owners): array
    {
        $rounds = $next = $result = [];
        foreach ($jobs as $id => $job) {
            $group = $owners[$id];
            $round = $next[$group] ?? 0;
            $rounds[$round][$id] = $job;
            $next[$group] = $round + 1;
        }
        foreach ($rounds as $round) {
            $result += $round;
        }

        return $result;
    }

    /** Stable order within tiers, with no change to the allocation per group. */
    public static function prioritize(array $groups): array
    {
        $wanted = getenv('NNTMUX_DE_WANTED') === '1' && config('nntmux.german_video_only');
        $tier = static function ($row) use ($wanted): int {
            $name = is_string($row) ? $row : ($row->name ?? $row->groupname);

            if ($wanted && in_array($name, ['alt.binaries.tv.deutsch', 'alt.binaries.hdtv.german'], true)) {
                return -2;
            }
            return match ($name) {
                'alt.binaries.tv.german', 'alt.binaries.tv.deutsch', 'alt.binaries.tv-german' => -1,
                'alt.binaries.hdtv.germany', 'alt.binaries.mpeg.tv.deutsch', 'alt.binaries.animation',
                'alt.binaries.appletv.tvshows', 'alt.binaries.hdtv.german', 'alt.binaries.barbarella', 'alt.binaries.illuminaten' => 0,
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
