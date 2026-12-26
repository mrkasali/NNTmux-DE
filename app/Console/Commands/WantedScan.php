<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UsenetGroup;
use App\Services\Binaries\{CrossPostOwnership, HeaderParser, HeaderStorageService, PartHandler, WantedQueue, WantedTitles};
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
        $lock = Cache::lock('de:wanted:scan', 3600);
        if (!$lock->get()) {
            $this->warn('Wunschsuche läuft bereits');
            return self::FAILURE;
        }
        try {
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
            $wishes = $wish ? ['requested' => $wish] : WantedQueue::wishes();
            ksort($wishes);
            $cursor = $this->option('resume') ? 'de:wanted:older:'.hash('sha256', json_encode($wishes, JSON_THROW_ON_ERROR)) : null;
            $matcher = new WantedTitles($wishes);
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
                $types = array_column($wishes, 'type');
                if (in_array('tv', $types, true)) {
                    $names = ['alt.binaries.tv.deutsch', 'alt.binaries.hdtv.german', 'alt.binaries.tv.german'];
                }
                if (in_array('movie', $types, true)) {
                    $names = array_unique([...$names, 'alt.binaries.hdtv.german', 'alt.binaries.dvd.german.repost',
                        'alt.binaries.dvd.horror.german', 'alt.binaries.dvd.german', 'alt.binaries.barbarella']);
                }
            }
            if (count($names) > 8) {
                throw new \InvalidArgumentException('Maximal acht Gruppen');
            }
            $groups = UsenetGroup::query()->where('active', 1)->whereIn('name', $names)->get()->keyBy('name');
            if ($local) {
                $this->local($groups, $matcher, $local);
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
                    $this->search($groups[$name]->toArray(), $matcher, $blocks, $offset, $cursor ? $cursor.':'.$name : null);
                    $success++;
                } catch (Throwable $e) {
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
        // Walk the primary key backwards. Bound rows examined even on sparse groups.
        while ($checked < $limit) {
            $query = DB::table('collections')->select(['id', 'groups_id', 'subject'])->orderByDesc('id');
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

    private function search(array $group, WantedTitles $matcher, int $blocks, int $offset, ?string $cursor): void
    {
        $name = $group['name'];
        $client = new NNTPService;
        $parser = new HeaderParser;
        $owner = new CrossPostOwnership;
        $storage = $this->option('apply') ? new HeaderStorageService : null;
        $stats = ['headers' => 0, 'matching_parts' => 0, 'different_files' => 0, 'submitted' => 0, 'failed' => 0];
        $found = [];
        try {
            if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
                throw new \RuntimeException('NNTP');
            }
            $state = $client->selectGroup($name);
            if (!is_array($state) || !isset($state['first'], $state['last'])) {
                throw new \RuntimeException('GROUP');
            }
            $first = max(1, (int) $state['first']);
            $hi = (int) $state['last'] - $offset;
            if ($cursor !== null) {
                $saved = (int) Cache::get($cursor, $hi);
                if ($saved > $hi) {
                    throw new \RuntimeException('Group numbering changed');
                }
                $hi = $saved;
            }
            for ($i = 0; $hi >= $first && $i < $blocks; $i++, $hi = $lo - 1) {
                $lo = max($first, $hi - 1999);
                $rows = $this->overview($client, $name, "$lo-$hi");
                if (!$rows && $cursor !== null) {
                    throw new \RuntimeException('Empty overview, cursor unchanged');
                }
                $stats['headers'] += count($rows);
                $parser->reset();
                $keep = [];
                foreach ($parser->parse($rows, $name)['headers'] as $row) {
                    if ($row['Number'] < $lo || $row['Number'] > $hi || PartHandler::validationError($row) !== null
                        || (int) $row['Bytes'] <= 0 || !$owner->isOwnedBy($row, $name)
                        || $matcher->candidate($name, $row['matches'][1]) === null) {
                        continue;
                    }
                    $found[$row['matches'][1]] = true;
                    $keep[] = $row;
                }
                $stats['matching_parts'] += count($keep);
                if ($storage && $keep) {
                    $stats['submitted'] += count($keep);
                    $stats['failed'] += count($storage->store($keep, $group, false));
                }
                if ($cursor !== null && $storage) {
                    if ($stats['failed'] || !Cache::put($cursor, $lo - 1, 604800)) {
                        throw new \RuntimeException('Unable to advance cursor');
                    }
                    $stats['next_high'] = $lo - 1;
                }
            }
        } finally {
            $stats['different_files'] = count($found);
            $this->line($name.' '.json_encode($stats, JSON_THROW_ON_ERROR));
            $client->doQuit();
        }
        if ($stats['failed']) {
            throw new \RuntimeException('Storage incomplete');
        }
    }
}
