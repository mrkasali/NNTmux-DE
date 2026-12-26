<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UsenetGroup;
use App\Services\Binaries\EpisodeGaps;
use App\Services\Binaries\EpisodePriority;
use App\Services\Binaries\EpisodeWindows;
use App\Services\Binaries\UploadHints;
use App\Services\Binaries\{CrossPostOwnership, HeaderParser, HeaderStorageService, PartHandler, WantedHistory, WantedPace, WantedQueue, WantedTitles};
use App\Services\NNTP\NNTPService;
use App\Services\Search\Support\ReleaseIndexProjection;
use App\Services\TmdbClient;
use App\Support\GermanVideo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Bounded, on-demand XOVER search. Never changes the normal scan pointers. */
final class WantedScan extends Command
{
    protected $signature = 'de:wunsch
        {--gaps : Nur konkrete Episoden aus der belegten Quellgruppe}
        {--type=tv : tv oder movie}
        {--title= : Titel ohne Release-Tags}
        {--tmdb= : Optional nur diese ID bei TMDB auflösen}
        {--alias=* : Weiterer Titel}
        {--year= : Filmjahr oder optionales Serienjahr}
        {--season= : Staffel}
        {--episode= : Episode}
        {--save : Wunsch dauerhaft für neue Header speichern}
        {--forget= : Nur einen manuell gespeicherten Wunsch per Kennung entfernen}
        {--group=* : Aktive Gruppe}
        {--catalog : Bis zu 5000 aktuelle Releases mit NZB-Status prüfen}
        {--local=0 : Zuletzt angelegte Sammlungen lokal prüfen, maximal 100000}
        {--blocks=0 : Je Gruppe 0 bis 20 Blöcke mit je 2000 Headern}
        {--days=0 : Nur Header der letzten 1 bis 90 Tage, 0 ohne Zeitgrenze}
        {--auto : Hintergrundlauf in genau einer Gruppe}
        {--resume : Ältere Header ab gespeichertem Suchstand lesen, mit --apply fortschreiben}
        {--offset=0 : Artikelabstand vom aktuellen Gruppenende}
        {--apply : Passende Header durch die normale Speicherung verarbeiten}';

    protected $description = 'Deutsche Wunschtitel verfolgen und gezielt nach aktuellen Uploads suchen';

    private function number(string $key, int $min, int $max): ?int
    {
        $raw = $this->option($key);
        if ($raw === null) {
            return null;
        }
        if (!ctype_digit((string) $raw) || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException('Ungültige Zahl für --'.$key);
        }
        return (int) $raw;
    }

    private function request(): ?array
    {
        $movie = $this->option('type') === 'movie';
        $id = $this->number('tmdb', 1, 2147483647);
        $year = $this->number('year', 1870, 2100);
        $season = $this->number('season', 0, 999);
        $episode = $this->number('episode', 0, 9999);
        $titles = array_merge([(string) $this->option('title')], $this->option('alias'));
        if ($id !== null) {
            $client = app(TmdbClient::class);
            $info = $movie ? $client->getMovie($id) : $client->getTvShow($id);
            if (!$info || (int) ($info['id'] ?? 0) !== $id || ($info['adult'] ?? false)) {
                throw new \InvalidArgumentException('TMDB-ID nicht verfügbar oder ausgeschlossen');
            }
            $titles[] = $info[$movie ? 'title' : 'name'] ?? '';
            $titles[] = $info[$movie ? 'original_title' : 'original_name'] ?? '';
            if ($movie) {
                $date = (int) substr($info['release_date'] ?? '', 0, 4);
                if ($date && $year && $date !== $year) {
                    throw new \InvalidArgumentException('Filmjahr und TMDB-ID widersprechen sich');
                }
                $year ??= $date;
            }
            $alt = $movie ? $client->getMovieAlternativeTitles($id) : $client->getTvAlternativeTitles($id);
            foreach ($alt['titles'] ?? $alt['results'] ?? [] as $row) {
                if (in_array($row['iso_3166_1'] ?? '', ['DE', 'AT', 'CH', 'GB', 'US'], true)) {
                    $titles[] = $row['title'] ?? '';
                }
            }
        }
        $titles = array_values(array_unique(array_filter(array_map('trim', $titles), 'strlen')));
        if (!$titles) {
            if ($this->option('save') || $year !== null || $season !== null || $episode !== null || $id !== null) {
                throw new \InvalidArgumentException('Titel oder TMDB-ID fehlt');
            }
            return null;
        }
        $wish = array_filter(['type' => $this->option('type'), 'titles' => $titles, 'year' => $year,
            'season' => $season, 'episode' => $episode], static fn ($value) => $value !== null);
        if ((new WantedTitles(['requested' => $wish]))->empty()) {
            throw new \InvalidArgumentException('Unbrauchbarer Titel');
        }
        return $wish;
    }

    public function handle(): int
    {
        if (!WantedQueue::enabled() || !in_array($this->option('type'), ['tv', 'movie'], true)) {
            $this->error('Strikter DE-Filter, NNTMUX_DE_WANTED=1 und gültiger Typ erforderlich');
            return self::FAILURE;
        }
        $auto = $this->option('auto');
        $scope = $this->option('group');
        $gaps = $this->option('gaps');
        if ($gaps && (!$auto || $this->option('title') || $this->option('alias') || $this->option('tmdb')
            || $this->option('save') || $this->option('forget') || count($scope) !== 1)) {
            return self::FAILURE;
        }
        if ($auto && (count($scope) !== 1 || !$this->option('resume') || !$this->option('apply')
            || $this->option('save') || $this->option('forget') || $this->option('days') !== '90')) {
            return self::FAILURE;
        }
        $renewable = $auto && WantedPace::enabled()
            && Cache::getStore() instanceof \Illuminate\Cache\RedisStore;
        $lease = $renewable ? EpisodePriority::LEASE : 3600;
        $lock = Cache::lock('de:wanted:scan'.($auto ? ':'.$scope[0] : ''), $lease);
        $acquired = $auto
            ? EpisodePriority::acquire($scope[0], $gaps, $lock->get(...), $lock->block(...))
            : $lock->get();
        if (! $acquired) {
            if ($gaps) {
                $slot = array_search($scope[0], \App\Support\NzbSourceGroups::names() ?? [], true);
                \App\Support\VideoFilterStats::event('Folgenpool', (int) $slot, 'scan_busy');
                return self::FAILURE;
            }
            $this->warn('Wunschsuche läuft bereits');
            return $auto ? self::SUCCESS : self::FAILURE;
        }
        try {
            $days = $this->number('days', 0, 90) ?? 0;
            $blocks = $this->number('blocks', 0, 20);
            $offset = $this->number('offset', 0, 2147483647);
            $local = $this->number('local', 0, 100000);
            if ($this->option('resume') && (!$blocks || $offset)) {
                throw new \InvalidArgumentException('--resume benötigt --blocks und keinen --offset');
            }
            if ($this->option('forget') !== null) {
                if ($blocks || $local || $this->option('catalog') || $this->option('save') || $this->option('apply') || $this->option('title') || $this->option('tmdb')) {
                    throw new \InvalidArgumentException('--forget einzeln verwenden');
                }
                WantedQueue::forget($this->option('forget'));
                $this->info('Wunsch entfernt');
                return self::SUCCESS;
            }
            $wish = $this->request();
            if ($gaps) {
                $plan = Cache::get(EpisodeGaps::KEY, []);
                $wishes = array_intersect_key($plan['wishes'] ?? [], $plan['sources'][$scope[0]] ?? []);
                if (!$wishes || $wish || $blocks > EpisodeGaps::MAX_BLOCKS || $offset || GermanVideo::excludedGroup($scope[0])
                    || ! \App\Support\NzbSourceGroups::allows($scope[0])) {
                    return self::FAILURE;
                }
            } else {
                $wishes = $wish ? ['requested' => $wish] : WantedQueue::wishes();
            }
            ksort($wishes);
            $cursor = $this->option('resume') ? 'de:wanted:older:'.$days.':'.hash('sha256', json_encode($wishes, JSON_THROW_ON_ERROR)) : null;
            $matcher = new WantedTitles($gaps ? EpisodeGaps::aliases($wishes) : $wishes);
            if ($matcher->empty()) {
                $this->warn('Keine Wunschtitel vorhanden');
                return self::SUCCESS;
            }
            if ($this->option('save')) {
                $this->info('Gespeichert '.WantedQueue::save($wish));
            }
            $this->info('Suchaufträge '.count($wishes));
            if ($this->option('catalog')) {
                $this->catalog($matcher);
            }
            if (!$blocks && !$local) {
                return self::SUCCESS;
            }
            $names = array_unique($this->option('group'));
            if (!$names) {
                $names = WantedHistory::plan($wishes);
            }
            $names = array_filter($names, \App\Support\NzbSourceGroups::allows(...));
            if ($scope && count($names) > 8) {
                throw new \InvalidArgumentException('Maximal acht Gruppen');
            }
            // Only the explicit gap job may sample an imported source without activating its full feed.
            $groups = UsenetGroup::query()->when(!$gaps, static fn ($q) => $q->where('active', 1))
                ->whereIn('name', $names)->get()->keyBy('name');
            $names = array_slice(array_values(array_filter($names, static fn ($name) => isset($groups[$name]))), 0, 8);
            $localKey = $gaps ? 'de:gaps:local:'.$cursor.':'.$scope[0] : null;
            if ($local && (!$localKey || !Cache::has($localKey))) {
                $this->local(array_map(static fn ($name) => $groups[$name], $names), $matcher, $local);
                if ($localKey && $names) {
                    Cache::put($localKey, true, 600);
                }
                if (!$blocks) {
                    return count($groups) ? self::SUCCESS : self::FAILURE;
                }
            }
            $success = $errors = 0;
            foreach ($names as $name) {
                if (!isset($groups[$name]) || GermanVideo::excludedGroup($name)) {
                    $this->warn('Gruppe inaktiv oder ausgeschlossen: '.$name);
                    continue;
                }
                try {
                    $guard = Cache::lock('de:wanted:worker:'.$name, $lease);
                    if (!$guard->get()) {
                        if ($gaps) {
                            \App\Support\VideoFilterStats::event('Episodensuche', (int) $groups[$name]->id, 'worker_busy');
                            return self::FAILURE;
                        }
                        $this->warn('Bereits aktiv '.$name);
                        if ($auto) {
                            return self::SUCCESS;
                        }
                        continue;
                    }
                    try {
                        $this->search($groups[$name]->toArray(), $matcher, $blocks, $offset,
                            $cursor ? $cursor.':'.$name : null, $days, $renewable ? [$lock, $guard] : []);
                    } finally {
                        $guard->release();
                    }
                    $success++;
                } catch (Throwable $e) {
                    if ($auto) {
                        \App\Support\VideoFilterStats::event('Wunsch90', (int) $groups[$name]->id, 'aborted');
                    }
                    $this->error($name.' abgebrochen ('.$e::class.')');
                    $errors++;
                }
            }
            return $success && !$errors ? self::SUCCESS : self::FAILURE;
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }

    private function catalog(WantedTitles $matcher): void
    {
        $hits = [];
        $checked = 0;
        $rows = DB::table('releases as r')->join('usenet_groups as g', 'g.id', '=', 'r.groups_id')
            ->where('r.nzbstatus', 1)->orderByDesc('r.id')->limit(5000)->get(['r.id', 'r.searchname', 'g.name']);
        foreach ($rows as $row) {
            $checked++;
            if ($matcher->candidate($row->name, (string) $row->searchname) !== null) {
                $hits[] = $row->id;
            }
        }
        $accepted = [];
        foreach (array_chunk($hits, 250) as $chunk) {
            foreach (ReleaseIndexProjection::query()->whereIn('r.id', $chunk)->where('r.nzbstatus', 1)->get() as $row) {
                if (GermanVideo::acceptsDocument((array) $row)) {
                    $accepted[$row->id] = true;
                }
            }
        }
        $this->line("Catalog checked=$checked strict_matches=".count($accepted));
    }

    private function local($groups, WantedTitles $matcher, int $limit): void
    {
        $names = [];
        foreach ($groups as $group) {
            if (!GermanVideo::excludedGroup($group->name)) {
                $names[$group->id] = $group->name;
            }
        }
        $before = null;
        $ids = [];
        $checked = $eligible = 0;
        // Walk the primary key backwards. Count only pending rows in the selected groups.
        while ($checked < $limit) {
            $query = DB::table('collections')->select(['id', 'groups_id', 'subject'])
                ->whereIn('groups_id', array_keys($names))->whereNull('releases_id')->orderByDesc('id');
            if ($before !== null) {
                $query->where('id', '<', $before);
            }
            $rows = $query->limit(min(1000, $limit - $checked))->get();
            if (!count($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $before = $row->id;
                $checked++;
                if (isset($names[$row->groups_id])) {
                    $eligible++;
                    if ($matcher->candidate($names[$row->groups_id], (string) $row->subject) !== null) {
                        $ids[] = (int) $row->id;
                    }
                }
            }
        }
        $promote = $this->option('apply') ? array_slice($ids, 0, 512) : [];
        WantedQueue::promote($promote);
        $this->line("Local checked=$checked selected_groups=$eligible matches=".count($ids)." submitted=".count($promote));
    }

    private function overview(NNTPService $client, string $name, string $range): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                if ($attempt && (!$client->reconnectForOverview() || !is_array($client->selectGroup($name, false, true)))) {
                    continue;
                }
                $rows = $client->getXOVER($range);
                if (is_array($rows)) {
                    return $rows;
                }
            } catch (\TypeError | \RuntimeException $error) {
                if ($attempt === 2) {
                    throw $error;
                }
            }
        }
        throw new \RuntimeException('XOVER');
    }

    private function search(array $group, WantedTitles $matcher, int $blocks, int $offset, ?string $cursor, int $days, array $leases): void
    {
        EpisodePriority::renew(...$leases);
        $name = $group['name'];
        $cutoff = $days ? time() - $days * 86400 : 0;
        $window = null;
        $sources = \App\Support\NzbSourceGroups::names();
        if ($this->option('gaps') && $cursor && $days === 90 && WantedPace::enabled()
            && count($sources ?? []) === 4 && ($slot = array_search($name, $sources, true)) !== false) {
            $root = 'de:gaps:windows:v1:'.$name.':'.(int) config('nntmux_nntp.use_alternate_nntp_server');
            $epoch = EpisodeWindows::epoch($root);
            $root .= ':'.$epoch;
            $confirmed = Cache::get($root.':dated', []);
            $window = EpisodeWindows::next($slot, intdiv(time(), 60), $confirmed);
            $cursor .= ':'.$root.':'.$window[0];
        }
        if ($cursor && $days && Cache::get($cursor.':done')) {
            $this->line($name.' Zeitfenster bereits geprüft');
            return;
        }
        $started = hrtime(true);
        $wallStart = microtime(true);
        $fetchNanos = 0;
        $client = new NNTPService;
        $paced = $this->option('auto') && WantedPace::enabled();
        $pace = $paced ? WantedPace::state($name) : [];
        $width = WantedPace::width($pace);
        $peakMs = 0;
        if ($paced) {
            $client->limitWantedOverview(WantedPace::IDLE);
        }
        $parser = new HeaderParser;
        $owner = new CrossPostOwnership;
        $storage = $this->option('apply') ? new HeaderStorageService : null;
        $stats = ['headers' => 0, 'matching_parts' => 0, 'different_files' => 0, 'submitted' => 0, 'failed' => 0];
        $stages = ['prefilter' => 0, 'no_segment' => 0, 'blacklisted' => 0, 'parsed' => 0,
            'title_pass' => 0, 'date_skip' => 0, 'invalid_part' => 0, 'other_owner' => 0];
        $found = [];
        $hints = $window !== null ? new UploadHints : null;
        try {
            $open = static function () use ($client, $name) {
                if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
                    throw new \RuntimeException('NNTP');
                }
                $state = $client->selectGroup($name);
                if (!is_array($state) || !isset($state['first'], $state['last'])) {
                    throw new \RuntimeException('GROUP');
                }
                return $state;
            };
            if ($paced) {
                try {
                    $state = WantedPace::network($open);
                } catch (\RuntimeException | \TypeError $e) {
                    $stats['open_deferred'] = 1;
                    return;
                }
            } else {
                $state = $open();
            }
            $first = max(1, (int) $state['first']);
            $hi = (int) $state['last'] - $offset;
            if ($window !== null) {
                $bounds = EpisodeWindows::bounds($root, $epoch, $window, $first, $hi,
                    static function (int $a, int $b) use ($client, $started, &$stats, $blocks) {
                        if ($blocks < 2 || hrtime(true) - $started > 15000000000) {
                            return null;
                        }
                        $stats['probes'] = ($stats['probes'] ?? 0) + 1;
                        try {
                            $rows = WantedPace::network(static fn () => $client->wantedOverview("$a-$b"));
                        } catch (\RuntimeException | \TypeError) {
                            $stats['deferred'] = 1;

                            return null;
                        }

                        return is_array($rows) ? $rows : null;
                    });
                if ($bounds === null) {
                    $stats['seeking'] = 1;

                    return;
                }
                // Charge at most 384 sample headers against one existing block.
                if (! empty($stats['probes'])) {
                    $blocks--;
                }
                [$first, $hi] = $bounds;
            }
            if ($cursor !== null) {
                $saved = (int) Cache::get($cursor, $hi);
                if ($saved > $hi) {
                    throw new \RuntimeException('Group numbering changed');
                }
                $hi = $saved;
            }
            if ($window !== null && $hi < $first) {
                Cache::put($cursor.':done', 1, 86400);

                return;
            }
            $anchor = $window === null && $this->option('auto') && $width === 4000 && $blocks > 1 ? WantedHistory::anchor((int) $group['id'], $matcher, $name) : null;
            $next = $hi;
            $old = 0;
            if ($paced && $cursor) {
                $edge = Cache::get($cursor.':edge', []);
                if (($edge['next'] ?? null) === $hi) {
                    $old = (int) $edge['span'];
                }
            }
            $buffer = null;
            $fast = $width === 4000 && $this->option('auto') && getenv('NNTMUX_DE_BATCH') === '1';
            for ($i = 0; $next >= $first && $i < $blocks; $i++) {
                // Drain both halves of a paired response before handing over the group.
                if ($buffer === null && $this->option('auto') && ! $this->option('gaps')
                    && EpisodePriority::waiting($name)) {
                    $stats['handoff'] = 1;
                    break;
                }
                if ($paced && $buffer === null && $i > 0 && (hrtime(true) - $started) >= WantedPace::SLICE * 1000000000) {
                    $stats['yielded'] = 1;
                    break;
                }
                $near = $i === 0 && $anchor >= $first && $anchor <= (int) $state['last'];
                $hi = $near ? min((int) $state['last'], $anchor + 1499) : $next;
                $lo = max($first, $hi - min(2000, $width) + 1);
                if ($near) {
                    $stats['near'] = 1;
                }
                if ($buffer !== null) {
                    $rows = $buffer;
                    $buffer = null;
                } else {
                    $pair = $fast && !$near && $i + 1 < $blocks && $lo - $first >= 2000;
                    $start = $pair ? $lo - 2000 : $lo;
                    $fetchStart = hrtime(true);
                    if ($paced) {
                        $stats['requests'] = ($stats['requests'] ?? 0) + 1;
                        try {
                            $rows = WantedPace::network(static fn () => $client->wantedOverview("$start-$hi"));
                            if (!is_array($rows) || !$rows) {
                                $stats['deferred'] = 1;
                                break;
                            }
                        } catch (\RuntimeException | \TypeError $e) {
                            $stats['deferred'] = 1;
                            break;
                        } finally {
                            $elapsed = hrtime(true) - $fetchStart;
                            $fetchNanos += $elapsed;
                            $peakMs = max($peakMs, (int) ceil($elapsed / 1000000));
                        }
                    } else {
                        $stats['requests'] = ($stats['requests'] ?? 0) + 1;
                        try {
                            $rows = $this->overview($client, $name, "$start-$hi");
                        } catch (\TypeError | \RuntimeException $error) {
                            if (!$pair) {
                                throw $error;
                            }
                            $rows = [];
                        }
                        if ($pair && !$rows) {
                            // Retry the same position at the original size, never jump a hole.
                            $fast = $pair = false;
                            $stats['requests']++;
                            $rows = $this->overview($client, $name, "$lo-$hi");
                        }
                        $fetchNanos += hrtime(true) - $fetchStart;
                    }
                    if ($pair) {
                        [$rows, $buffer] = WantedHistory::split($rows, $start, $hi);
                    }
                }
                if (!$rows && $near) {
                    continue;
                }
                if (!$rows && $paced) {
                    $stats['deferred'] = 1;
                    break;
                }
                if (!$rows && $cursor !== null) {
                    throw new \RuntimeException('Empty overview, cursor unchanged');
                }
                [$valid, $older, $sample] = $days ? WantedHistory::dateState($rows, $cutoff) : [true, false, 0];
                if ($days && $rows && !$valid) {
                    throw new \RuntimeException('Missing overview dates');
                }
                $stats['headers'] += count($rows);
                if ($sample && !$near) {
                    $stats['sample_age_days'] = max(0, intdiv(time() - $sample, 86400));
                }
                $rows = array_filter($rows, static fn ($row) => $matcher->possible($row['Subject'] ?? '')
                    || ($hints && UploadHints::possible($row['Subject'] ?? '')));
                $parser->reset();
                $keep = [];
                $parsed = $parser->parse($rows, $name);
                $stages['prefilter'] += count($rows);
                $stages['no_segment'] += $parsed['notYEnc'];
                $stages['blacklisted'] += $parsed['blacklisted'];
                $stages['parsed'] += count($parsed['headers']);
                $parity = $hints ? UploadHints::parity($parsed['headers']) : [];
                foreach ($parsed['headers'] as $row) {
                    $direct = $matcher->candidate($name, $row['matches'][1]) !== null;
                    if (! $direct && (! $hints || ! UploadHints::possible($row['Subject']))) {
                        continue;
                    }
                    $timestamp = $days ? WantedHistory::timestamp($row['Date'] ?? null) : 0;
                    if ($days && ($timestamp < $cutoff || $timestamp > time() + 300)) {
                        $stages['date_skip']++;
                        continue;
                    }
                    if ($row['Number'] < $lo || $row['Number'] > $hi || PartHandler::validationError($row) !== null
                        || (int) $row['Bytes'] <= 0) {
                        $stages['invalid_part']++;
                        continue;
                    }
                    if (!$owner->isOwnedBy($row, $name)) {
                        $stages['other_owner']++;
                        continue;
                    }
                    if (! $direct) {
                        if ($hints->stats['hint_unavailable'] || hrtime(true) - $started >= WantedPace::SLICE * 1000000000) {
                            continue;
                        }
                        $hint = $hints->identify($row, $parity, $name, $matcher,
                            static fn ($id, $limit) => WantedPace::network(static fn () => $client->episodeBody($id, $limit)));
                        if ($hint === null) {
                            continue;
                        }
                        $row['_episodeHint'] = $hint;
                    }
                    $stages['title_pass']++;
                    $found[$row['matches'][1]] = true;
                    $keep[] = $row;
                }
                $stats['matching_parts'] += count($keep);
                if ($storage && $keep) {
                    EpisodePriority::renew(...$leases);
                    $stats['submitted'] += count($keep);
                    $stats['failed'] += count($storage->store($keep, $group, false));
                }
                if ($near) {
                    continue;
                }
                $next = $lo - 1;
                $old = $older ? $old + ($hi - $lo + 1) : 0;
                if ($cursor !== null && $storage) {
                    EpisodePriority::renew(...$leases);
                    if ($stats['failed'] || !Cache::put($cursor, $lo - 1, 604800)) {
                        throw new \RuntimeException('Unable to advance cursor');
                    }
                    $stats['next_high'] = $lo - 1;
                    if ($paced && $old > 0) {
                        Cache::put($cursor.':edge', ['next' => $next, 'span' => $old], 604800);
                    }
                }
                if ($days && ($old >= 4000 || $next < $first)) {
                    $stats['boundary'] = true;
                    if ($cursor && $storage) {
                        Cache::put($cursor.':done', 1, $window !== null && $window[0] > 0 ? 90 * 86400 : 86400);
                        Cache::forget($cursor);
                        if ($paced) {
                            Cache::forget($cursor.':edge');
                        }
                    }
                    break;
                }
                if ($hints && $hints->stats['hint_unavailable']) {
                    // A timed-out BODY may have left the socket between frames.
                    break;
                }
            }
        } finally {
            if ($paced) {
                $stats['small'] = (int) ($width < 4000);
                if ($peakMs || isset($stats['open_deferred'])) {
                    WantedPace::record($name, $pace, $peakMs, isset($stats['deferred']) || isset($stats['open_deferred']));
                }
            }
            if ($this->option('auto')) {
                if ($this->option('gaps')) {
                    $gapStats = new \App\Support\VideoFilterStats;
                    $gapStats->count('Episodensuche', (int) $group['id'], 'runs', 1);
                    $gapStats->count('Episodensuche', (int) $group['id'], 'active_ms', max(1, (int) round((hrtime(true) - $started) / 1000000)));
                    if ($window !== null) {
                        $gapStats->count('Episodensuche', (int) $group['id'], 'window_'.$window[0], $stats['headers']);
                    }
                    foreach (['headers', 'matching_parts', 'submitted', 'failed', 'deferred', 'open_deferred', 'requests', 'probes', 'seeking'] as $metric) {
                        $gapStats->count('Episodensuche', (int) $group['id'], $metric, (int) ($stats[$metric] ?? 0));
                    }
                    $stages += $hints?->stats ?? [];
                    foreach ($stages as $metric => $amount) {
                        $gapStats->count('Episodensuche', (int) $group['id'], $metric, $amount);
                    }
                    $gapStats->flush();
                    $ageHours = isset($stats['next_high']) && ! empty($sample) && empty($near)
                        ? round((time() - $sample) / 3600, 2) : null;
                    if ($window !== null && ! $stats['failed'] && EpisodeWindows::inRange($window, $ageHours)) {
                        $confirmed[$window[0]] = true;
                        Cache::put($root.':dated', $confirmed, 86400);
                    }
                    Cache::put('de:gaps:last:'.$name, [
                        'start' => $wallStart, 'end' => microtime(true),
                        'headers' => $stats['headers'], 'failed' => $stats['failed'],
                        'stages' => $stages, 'matched' => $stats['matching_parts'],
                        'lease_seconds' => $leases ? EpisodePriority::LEASE : null,
                        'window' => $window, 'probes' => $stats['probes'] ?? 0, 'seeking' => $stats['seeking'] ?? 0,
                        'age_hours' => $ageHours,
                    ], 300);
                }
                \App\Support\VideoFilterStats::event('Wunsch90', (int) $group['id'], 'runs');
                $stats['active_ms'] = max(1, (int) round((hrtime(true) - $started) / 1000000));
                $stats['overview_ms'] = (int) round($fetchNanos / 1000000);
                \App\Support\VideoFilterStats::event('Wunsch90', (int) $group['id'], 'timed_headers', $stats['headers']);
                if (isset($stats['sample_age_days'], $stats['next_high'])) {
                    \App\Support\VideoFilterStats::event('Wunsch90', (int) $group['id'], 'age_d_'.min(90, $stats['sample_age_days']));
                }
                foreach (['headers', 'matching_parts', 'failed', 'near', 'boundary', 'requests', 'active_ms', 'overview_ms', 'small', 'deferred', 'open_deferred', 'yielded', 'handoff'] as $metric) {
                    if (!empty($stats[$metric])) {
                        \App\Support\VideoFilterStats::event('Wunsch90', (int) $group['id'], $metric, $stats[$metric]);
                    }
                }
            }
            $stats['different_files'] = count($found);
            $this->line($name.' '.json_encode($stats, JSON_THROW_ON_ERROR));
            $client->doQuit();
        }
        if ($stats['failed']) {
            throw new \RuntimeException('Storage incomplete');
        }
    }
}
