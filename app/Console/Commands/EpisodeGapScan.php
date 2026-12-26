<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\EpisodeGaps;
use App\Services\Binaries\WantedPace;
use App\Services\Binaries\WantedQueue;
use App\Services\Search\Support\ReleaseIndexProjection;
use App\Services\TmdbClient;
use App\Support\VideoFilterStats;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class EpisodeGapScan extends Command
{
    protected $signature = 'de:folgen {--apply : Suchplan aktualisieren} {--tmdb : Verknüpfte Staffeln prüfen}
        {--scan : Eine Quellgruppe gezielt prüfen} {--refresh : Plan sofort neu berechnen}
        {--slot= : Unabhängiger Suchprozess 0 bis 4, nur mit vorhandenem Plan}';

    protected $description = 'Serienlücken aus dem deutschen Bestand ermitteln und gezielt suchen';

    private int $remaining = 32;

    private function aired(int $id, string $title, int $season): array
    {
        try {
            $client = app(TmdbClient::class);
            if (! $client->isConfigured()) {
                return [];
            }
            $show = Cache::remember('de:gap:show:'.$id, 86400, function () use ($client, $id) {
                return $this->remaining-- > 0 ? ($client->getTvShow($id) ?: []) : null;
            });
            if ((int) ($show['id'] ?? 0) !== $id || ($show['adult'] ?? false)
                || ! in_array($title, [EpisodeGaps::title($show['name'] ?? ''), EpisodeGaps::title($show['original_name'] ?? '')], true)) {
                return [];
            }
            $data = Cache::remember("de:gap:season:$id:$season", 43200, function () use ($client, $id, $season) {
                return $this->remaining-- > 0 ? ($client->getTvSeason($id, $season) ?: []) : null;
            });
            $episodes = [];
            foreach ($data['episodes'] ?? [] as $row) {
                $date = $row['air_date'] ?? '';
                if ((int) ($row['season_number'] ?? 0) === $season && preg_match('/^\d{4}-\d\d-\d\d$/D', $date)
                    && $date <= gmdate('Y-m-d') && $date > '1900-01-01') {
                    $episodes[] = (int) $row['episode_number'];
                }
            }

            return $episodes;
        } catch (Throwable) {
            return [];
        }
    }

    public function handle(): int
    {
        if (! WantedQueue::enabled() || ($this->option('scan') && ! $this->option('apply'))) {
            $this->error('Strikter DE-Filter und Wunschsuche erforderlich. --scan benötigt --apply.');

            return self::FAILURE;
        }
        $this->remaining = 32;
        $slot = $this->option('slot');
        if ($slot !== null) {
            if (! $this->option('scan') || $this->option('refresh') || ! ctype_digit((string) $slot)
                || (int) $slot >= EpisodeGaps::WORKERS) {
                return self::FAILURE;
            }
            // Only the planner queries the full catalog and TMDB, even on a cold start.
            $cached = Cache::get(EpisodeGaps::KEY);
            if (! $cached) {
                VideoFilterStats::event('Folgenpool', (int) $slot, 'no_plan');

                return self::SUCCESS;
            }
            $source = EpisodeGaps::source(array_keys($cached['sources']), (int) $slot, intdiv(time(), 60));
            if ($source === null) {
                return self::SUCCESS;
            }
            if (WantedPace::enabled() && (WantedPace::state($source)['pause'] ?? 0) > time()) {
                VideoFilterStats::event('Folgenpool', (int) $slot, 'cooldown');

                return self::SUCCESS;
            }
            VideoFilterStats::event('Folgenpool', (int) $slot, 'started');
            $result = $this->scanSource($source);
            VideoFilterStats::event('Folgenpool', (int) $slot, $result === self::SUCCESS ? 'finished' : 'error');

            return $result;
        }
        $plan = $this->option('scan') && ! $this->option('refresh') ? Cache::get(EpisodeGaps::KEY) : null;
        if (! $plan) {
            $gaps = new EpisodeGaps;
            $checked = 0;
            $query = ReleaseIndexProjection::query()->where('r.nzbstatus', 1)->whereBetween('r.categories_id', [5000, 5999]);
            foreach ($query->lazyById(250, 'r.id', 'id') as $row) {
                $gaps->observe((array) $row);
                $checked++;
            }
            $plan = $gaps->plan($this->option('tmdb') ? $this->aired(...) : null);
            $plan['checked'] = $checked;
            if ($this->option('apply')) {
                $previous = Cache::get(EpisodeGaps::KEY, [])['wishes'] ?? [];
                $filled = $gaps->filled($previous);
                Cache::put(EpisodeGaps::KEY, $plan, 1800);
                VideoFilterStats::event('Folgenpool', 0, 'filled', $filled);
                $this->line(json_encode(['previous' => count($previous), 'filled' => $filled], JSON_THROW_ON_ERROR));
            }
        }
        $groups = array_keys($plan['sources']);
        $this->line(json_encode(['checked' => $plan['checked'], 'gaps' => count($plan['wishes']),
            'series' => $plan['counts'], 'groups' => $groups, 'ambiguous' => $plan['skipped']], JSON_THROW_ON_ERROR));
        if (! $this->option('scan') || ! $groups) {
            return self::SUCCESS;
        }
        // Prefer high-yield groups but guarantee a turn for smaller sources.
        $rotation = count($groups) > 1 ? [$groups[0], ...$groups] : $groups;
        $index = (int) Cache::get('de:gaps:position', 0);
        $group = $rotation[$index % count($rotation)];
        Cache::put('de:gaps:position', $index + 1, 86400);

        return $this->scanSource($group);
    }

    private function scanSource(string $group): int
    {
        $paced = WantedPace::enabled();
        $blocks = EpisodeGaps::blocks($paced, $paced ? WantedPace::state($group) : []);

        return $this->call('de:wunsch', ['--gaps' => true, '--group' => [$group], '--local' => 10000,
            '--days' => '90', '--blocks' => $blocks, '--auto' => true, '--resume' => true, '--apply' => true]);
    }
}
