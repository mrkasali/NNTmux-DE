<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Support\GermanVideo;
use App\Support\NzbSourceGroups;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class WantedHistory
{
    /** Prior evidence selects groups only. It never establishes identity. */
    public static function groups(array $wishes, array $learned = []): array
    {
        if (($allowed = NzbSourceGroups::names()) !== null) {
            return $wishes ? $allowed : [];
        }
        $names = [];
        foreach ($wishes as $id => $wish) {
            foreach ($learned[$id] ?? [] as $group) {
                $names[] = $group;
            }
            foreach ($wish['titles'] as $title) {
                $key = strtolower(preg_replace('/[ ._-]+/', '', $title));
                if ($key === 'onepiece') {
                    array_push($names, 'alt.binaries.anime.german', 'alt.binaries.dvd.german', 'alt.binaries.barbarella');
                } elseif ($key === 'familyguy') {
                    $names[] = 'alt.binaries.hdtv.german';
                }
            }
        }
        $types = array_column($wishes, 'type');
        if (in_array('tv', $types, true)) {
            array_push($names, 'alt.binaries.tv.deutsch', 'alt.binaries.hdtv.german', 'alt.binaries.tv.german');
        }
        if (in_array('movie', $types, true)) {
            array_push($names, 'alt.binaries.hdtv.german', 'alt.binaries.dvd.german.repost',
                'alt.binaries.dvd.horror.german', 'alt.binaries.dvd.german', 'alt.binaries.barbarella');
        }
        return array_values(array_filter(array_unique($names), static fn ($g) => !GermanVideo::excludedGroup($g)));
    }

    public static function learn(string $id, string $group): void
    {
        $key = 'de:wanted:found:'.hash('sha256', $id);
        $old = Cache::get($key, []);
        if (!in_array($group, $old, true)) {
            Cache::put($key, array_slice([$group, ...$old], 0, 8), 90 * 86400);
        }
    }

    public static function plan(array $wishes): array
    {
        if (NzbSourceGroups::names() !== null) {
            return self::groups($wishes);
        }
        $keys = [];
        foreach ($wishes as $id => $_) {
            $keys[$id] = 'de:wanted:found:'.hash('sha256', (string) $id);
        }
        $values = $keys ? Cache::many(array_values($keys)) : [];
        return self::groups($wishes, array_map(static fn ($key) => $values[$key] ?? [], $keys));
    }

    public static function timestamp(mixed $date): int
    {
        if (is_int($date) || (is_string($date) && ctype_digit($date))) {
            return (int) $date;
        }
        return is_string($date) && trim($date) !== '' ? (int) strtotime($date) : 0;
    }

    /** A recent row disproves an old block. No need to parse the other dates
     * unless their subjects actually match a wish. */
    public static function dateState(array $rows, int $cutoff): array
    {
        $valid = $unknown = false;
        $oldest = PHP_INT_MAX;
        foreach ($rows as $row) {
            $stamp = self::timestamp($row['Date'] ?? null);
            if ($stamp <= 0) {
                $unknown = true;
                continue;
            }
            $valid = true;
            $oldest = min($oldest, $stamp);
            if ($stamp >= $cutoff) {
                return [true, false, $stamp];
            }
        }
        return [$valid, $valid && !$unknown, $valid ? $oldest : 0];
    }

    /** Fetch two adjacent logical blocks together while preserving individual
     * checkpoints and the original empty-block stop. */
    public static function split(array $rows, int $low, int $high): array
    {
        $upper = $lower = [];
        foreach ($rows as $row) {
            $number = (int) ($row['Number'] ?? 0);
            if ($number < $low || $number > $high) {
                continue;
            }
            if ($number >= $high - 1999) {
                $upper[] = $row;
            } else {
                $lower[] = $row;
            }
        }
        return [$upper, $lower];
    }

    public static function older(array $rows, int $cutoff): bool
    {
        return self::dateState($rows, $cutoff)[1];
    }

    public static function rotate(array $names, int $position, int $slots): array
    {
        if (!$names || $slots < 1) {
            return [];
        }
        $position %= count($names);
        return array_slice([...array_slice($names, $position), ...array_slice($names, 0, $position)], 0, $slots);
    }

    /** Leave at least half the pool for normal headers. Never start a second
     * historical job for a group already queued or running in this pool. */
    public static function capacity(int $workers, array $keys, bool $fast): array
    {
        $busy = [];
        foreach ($keys as $key) {
            if (is_string($key) && str_starts_with($key, 'wanted:')) {
                $busy[] = explode(':', $key, 3)[1];
            }
        }
        $slots = min($fast ? 4 : 2, intdiv($workers, 2));
        return [max(0, $slots - count($busy)), $busy];
    }

    public static function jobs(int $workers, array $keys = []): array
    {
        try {
            $fast = getenv('NNTMUX_DE_WANTED_PARALLEL') === '1';
            [$slots, $busy] = self::capacity($workers, $keys, $fast);
            if (!$slots || getenv('NNTMUX_DE_HISTORY') !== '90' || !WantedQueue::enabled()
                || !Cache::add('de:wanted:tick', 1, $fast ? 30 : 60)) {
                return [];
            }
            $jobs = [];
            if (NzbSourceGroups::names() === null && getenv('NNTMUX_DE_JOURNAL') === '1' && config('nntmux.german_video_only')
                && !in_array('tv-journal', $busy, true) && Cache::add('de:journal:tick', 1, 30)
                && \Illuminate\Support\Facades\Schema::hasTable('de_segment_replay')
                && DB::table('de_segment_replay')->exists()) {
                $jobs['wanted:tv-journal'] = [PHP_BINARY, base_path('artisan'), 'de:tv-konflikte',
                    '--journal', '--verify', '--apply', '--rotate'];
                if (--$slots === 0) {
                    return $jobs;
                }
            }
            $wishes = WantedQueue::wishes();
            if (!$wishes) {
                return $jobs;
            }
            $names = self::plan($wishes);
            $active = DB::table('usenet_groups')->where('active', 1)->whereIn('name', $names)->pluck('name')->all();
            $names = array_values(array_intersect($names, $active));
            ksort($wishes);
            $prefix = 'de:wanted:older:90:'.hash('sha256', json_encode($wishes, JSON_THROW_ON_ERROR)).':';
            $names = array_values(array_filter($names, static fn ($name) => ! EpisodePriority::waiting($name)
                && !Cache::get($prefix.$name.':done')));
            $next = (int) Cache::get('de:wanted:rotation', 0);
            if (WantedPace::enabled()) {
                $states = [];
                foreach (array_unique([...$names, ...$busy]) as $group) {
                    $states[$group] = WantedPace::state($group);
                }
                [$selected, $next, $probe] = WantedPace::select($names, $states, $busy, $slots, $next,
                    (int) Cache::get('de:wanted:slow-rotation', 0), time());
                Cache::put('de:wanted:slow-rotation', $probe, 86400);
            } else {
                $selected = [];
                foreach (self::rotate($names, $next, count($names)) as $name) {
                    $next++;
                    if (in_array($name, $busy, true)) {
                        continue;
                    }
                    $selected[] = $name;
                    if (count($selected) >= $slots) {
                        break;
                    }
                }
            }
            Cache::put('de:wanted:rotation', $next, 86400);
            foreach ($selected as $name) {
                $jobs['wanted:'.$name] = [PHP_BINARY, base_path('artisan'), 'de:wunsch', '--auto',
                    '--group='.$name, WantedPace::enabled() ? '--blocks=12' : '--blocks=6', '--days=90', '--resume', '--apply'];
            }
            return $jobs;
        } catch (Throwable) {
            return [];
        }
    }

    /** One nearby overview block for a nearly complete wish. No BODY or direct attachment. */
    public static function anchor(int $group, WantedTitles $matcher, string $name): ?int
    {
        $ids = WantedQueue::ids();
        if (!$ids) {
            return null;
        }
        $files = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->whereIn('c.id', $ids)->where('c.groups_id', $group)->whereNull('c.releases_id')
            ->where('c.totalfiles', '>', 0)->whereColumn('b.currentparts', '<', 'b.totalparts')
            ->whereRaw('b.currentparts * 10 >= b.totalparts * 9')
            ->whereRaw('(SELECT COUNT(*) FROM binaries x WHERE x.collections_id = c.id) * 10 >= c.totalfiles * 9')
            ->orderByRaw('b.totalparts - b.currentparts')->orderByDesc('b.id')
            ->limit(32)->get(['b.id', 'b.name', 'c.subject']);
        foreach ($files as $file) {
            if (($matcher->candidate($name, (string) $file->name) ?? $matcher->candidate($name, (string) $file->subject)) === null
                || !Cache::add('de:wanted:near:'.$file->id, 1, 3600)) {
                continue;
            }
            $number = DB::table('parts')->where('binaries_id', $file->id)->orderBy('partnumber')->value('number');
            if ($number > 0) {
                return (int) $number;
            }
        }
        return null;
    }
}
