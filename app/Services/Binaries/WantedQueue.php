<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Support\VideoFilterStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** An optional ordering hint. Redis or metadata failures never interrupt storage. */
final class WantedQueue
{
    private const KEY = 'de:wanted:ids:v1';
    private ?WantedTitles $titles = null;
    private int $refresh = 0;

    public static function enabled(): bool
    {
        return getenv('NNTMUX_DE_WANTED') === '1' && config('nntmux.german_video_only');
    }

    /** @return array<string,array<string,mixed>> */
    public static function wishes(): array
    {
        $path = storage_path('app/private/wanted-de.json');
        $manual = is_file($path) ? json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : [];
        if (!is_array($manual) || count($manual) > 1000) {
            throw new \InvalidArgumentException('Invalid wanted-de.json');
        }
        try {
            $entries = Cache::remember('de:wanted:catalog:v1', 60, static function () {
                $rows = DB::table('watchlist_items as w')
                    ->leftJoin('movieinfo as m', 'm.imdbid', '=', 'w.imdbid')
                    ->leftJoin('videos as v', 'v.id', '=', 'w.videos_id')
                    ->select(['w.media_type', 'w.imdbid', 'w.videos_id', 'm.year', 'm.title as movie', 'v.title as show_title'])
                    ->distinct()->orderBy('w.media_type')->orderBy('w.imdbid')->orderBy('w.videos_id')->limit(2000)->get();
                $items = [];
                foreach ($rows as $row) {
                    if ($row->media_type === 'movie' && $row->movie && (int) $row->year >= 1870 && (int) $row->year <= 2100) {
                        $items['movie:'.$row->imdbid] = ['type' => 'movie', 'titles' => [$row->movie], 'year' => (int) $row->year];
                    } elseif ($row->media_type === 'tv' && $row->show_title) {
                        $items['tv:'.$row->videos_id] = ['type' => 'tv', 'titles' => [$row->show_title]];
                    }
                }
                return $items;
            });
        } catch (Throwable) {
            $entries = [];
        }
        // Avoid registering a second, ambiguous copy of a manually followed title.
        $manualKeys = [];
        foreach ($manual as $wish) {
            if (!isset($wish['season']) && !(($wish['type'] ?? '') === 'tv' && isset($wish['year']))) {
                foreach ($wish['titles'] ?? [] as $name) {
                    $manualKeys[$wish['type'].'|'.mb_strtolower($name).'|'.($wish['year'] ?? '')] = true;
                }
            }
        }
        foreach ($entries as $id => $entry) {
            if (!isset($manualKeys[$entry['type'].'|'.mb_strtolower($entry['titles'][0]).'|'.($entry['year'] ?? '')])) {
                $manual[$id] ??= $entry;
            }
        }
        return $manual;
    }

    /** Called after commit, once per chunk with distinct names only. */
    public function observe(array $group, array $names): void
    {
        if (!$names || !self::enabled()) {
            return;
        }
        try {
            if ($this->refresh <= time()) {
                $this->refresh = time() + 60;
                $wishes = self::wishes();
                if (getenv('NNTMUX_DE_GAPS') === '1') {
                    $existing = [];
                    foreach ($wishes as $wish) {
                        if (isset($wish['episode'])) {
                            foreach ($wish['titles'] as $title) {
                                $existing[EpisodeGaps::title($title)][$wish['season']][$wish['episode']] = true;
                            }
                        }
                    }
                    foreach (Cache::get(EpisodeGaps::KEY, [])['wishes'] ?? [] as $id => $gap) {
                        if (!isset($existing[$gap['titles'][0]][$gap['season']][$gap['episode']])) {
                            $wishes[$id] = $gap;
                        }
                    }
                }
                $this->titles = new WantedTitles($wishes);
            }
            if (!$this->titles || $this->titles->empty()) {
                return;
            }
            $ids = $matched = [];
            foreach ($names as $subject => $collection) {
                $wish = $this->titles->candidate($group['name'], (string) $subject);
                if ($wish !== null) {
                    $matched[$wish] = true;
                    $ids[(int) $collection] = true;
                }
            }
            if (!$ids) {
                return;
            }
            self::promote(array_keys($ids));
            foreach (array_keys($matched) as $wish) {
                WantedHistory::learn((string) $wish, $group['name']);
            }
            VideoFilterStats::event('Wunschtitel', (int) $group['id'], 'Treffer im Block', count($ids));
        } catch (Throwable) {
            VideoFilterStats::event('Wunschtitel', (int) $group['id'], 'Priorisierung fehlgeschlagen');
        }
    }

    public static function promote(array $ids): void
    {
        if (!$ids || !self::enabled()) {
            return;
        }
        Redis::connection()->pipeline(static function ($pipe) use ($ids) {
            $now = time();
            foreach ($ids as $id) {
                $pipe->zadd(self::KEY, $now, (string) (int) $id);
            }
            $pipe->zremrangebyrank(self::KEY, 0, -513);
            $pipe->expire(self::KEY, 86400);
        });
    }

    public static function save(array $wish): string
    {
        if ((new WantedTitles(['manual' => $wish]))->empty()) {
            throw new \InvalidArgumentException('Invalid wish');
        }
        $key = 'manual:'.substr(hash('sha256', json_encode($wish, JSON_THROW_ON_ERROR)), 0, 20);
        self::update($key, $wish);
        return $key;
    }

    public static function forget(string $key): void
    {
        if (!preg_match('/^manual:[0-9a-f]{20}$/D', $key)) {
            throw new \InvalidArgumentException('Ungültige Wunschkennung');
        }
        self::update($key, null);
    }

    private static function update(string $key, ?array $wish): void
    {
        $path = storage_path('app/private/wanted-de.json');
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true)) {
            throw new \RuntimeException('Cannot create private directory');
        }
        $lock = fopen($path.'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock wanted list');
        }
        try {
            $entries = is_file($path) ? json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : [];
            if ($wish === null) {
                if (!isset($entries[$key])) {
                    throw new \InvalidArgumentException('Unbekannte Wunschkennung');
                }
                unset($entries[$key]);
            } else {
                $entries[$key] = $wish;
            }
            if (count($entries) > 1000 || ($entries && (new WantedTitles($entries))->empty())) {
                throw new \InvalidArgumentException('Invalid wanted list');
            }
            $tmp = tempnam(dirname($path), 'wishes-');
            $json = json_encode($entries, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
            if (!$tmp || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
                throw new \RuntimeException('Cannot save wanted list');
            }
        } finally {
            fclose($lock);
        }
    }

    public static function ids(): array
    {
        if (!self::enabled()) {
            return [];
        }
        try {
            return array_map('intval', Redis::connection()->zrevrangebyscore(self::KEY, '+inf', time() - 86400));
        } catch (Throwable) {
            return [];
        }
    }

    public static function prioritize(array $regular, array $wanted, int $limit): array
    {
        if (!$wanted || $limit < 2) {
            return $regular;
        }
        $rows = [];
        foreach (array_slice($wanted, 0, intdiv($limit, 2)) as $row) {
            $rows[$row->id] = $row;
        }
        foreach ($regular as $row) {
            $rows[$row->id] ??= $row;
        }
        return array_slice(array_values($rows), 0, $limit);
    }
}
