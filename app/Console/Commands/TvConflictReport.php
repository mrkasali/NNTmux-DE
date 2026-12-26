<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\WantedPace;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\ConflictJournal;
use App\Services\Yenc\TvConflicts;
use App\Services\Yenc\TvConflictRepair;
use Illuminate\Support\Facades\Cache;
use App\Support\GermanVideo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class TvConflictReport extends Command
{
    protected $signature = 'de:tv-konflikte
        {--group= : Eine aktive deutsche TV-Gruppe für das Journal}
        {--rotate : Nächste aktive Gruppe mit HDTV-Vorrang}
        {--journal : Offene TV-Konflikte und historische Header prüfen}
        {--diagnose : Frühere unbestätigte Artikel gezielt erneut prüfen}
        {--initialize : Journal anlegen und historische Grenzen einmalig festhalten}
        {--overview : Mit aktuellen Headern vergleichen}
        {--verify : yEnc mit einem gemeinsamen 64-MiB-Budget prüfen}
        {--apply : Nur bestätigte Segmente separat speichern}
        {--original46 : Älteste 46 Einträge des unverdrängten Puffers prüfen}
        {--expect= : Erwartete Anzahl Artikel für den Schreibmodus}';
    protected $description = 'Segmentkonflikte in deutschen TV-Gruppen prüfen und optional getrennt speichern';

    public function handle(): int
    {
        if (($this->option('rotate') || $this->option('group') !== null)
            && (!$this->option('journal') || ($this->option('rotate') && $this->option('group') !== null))) {
            return self::FAILURE;
        }
        if ($this->option('diagnose') && (!$this->option('journal') || $this->option('initialize'))) {
            return self::FAILURE;
        }
        if ($this->option('initialize') && !$this->option('journal')) {
            return self::FAILURE;
        }
        if ($this->option('journal') && (!$this->option('apply') || !$this->option('verify')
            || $this->option('original46') || $this->option('expect'))) {
            return self::FAILURE;
        }
        if (!$this->option('journal') && $this->option('apply') && (!$this->option('verify') || !$this->option('expect'))) {
            $this->error('Schreibmodus benötigt --verify und --expect.');
            return self::FAILURE;
        }
        if (!$this->option('verify')) {
            return $this->inspect();
        }
        $lock = Cache::lock('de:tv-conflicts:repair', 7200);
        if ($this->option('group') !== null) {
            $lock->block(90);
        } elseif (!$lock->get()) {
            return self::FAILURE;
        }
        try {
            return $this->inspect();
        } finally {
            $lock->release();
        }
    }

    private function inspect(): int
    {
        $group = $this->option('group') ?? ConflictJournal::GROUP;
        if (!config('nntmux.german_video_only')) {
            return self::FAILURE;
        }
        if ($this->option('rotate')) {
            $active = DB::table('usenet_groups')->where('active', 1)->where('first_record', '>', 0)
                ->whereColumn('last_record', '>=', 'first_record')->whereIn('name', ConflictJournal::GROUPS)
                ->pluck('name')->all();
            $order = ConflictJournal::rotation($active);
            if (!$order) {
                return self::FAILURE;
            }
            $turn = (int) Cache::get('de:journal:rotation', 0) % count($order);
            $group = $order[$turn];
            Cache::put('de:journal:rotation', ($turn + 1) % count($order), 86400);
        }
        if (!in_array($group, ConflictJournal::GROUPS, true)) {
            return self::FAILURE;
        }
        $id = (int) DB::table('usenet_groups')->where('name', $group)->where('active', 1)->value('id');
        if (!$id) {
            return self::FAILURE;
        }
        if ($this->option('journal')) {
            $start = hrtime(true);
            \App\Support\VideoFilterStats::event('TV-Lauf', $id, 'started');
            try {
                $result = ConflictJournal::run($id, (bool) $this->option('initialize'), (bool) $this->option('diagnose'), $group);
            } catch (\Throwable $error) {
                $category = match (true) {
                    $error instanceof \PDOException => 'database',
                    $error->getMessage() === 'NNTP overview deadline' => 'timeout',
                    in_array($error->getMessage(), ['NNTP', 'XOVER', 'Ambiguous overview'], true) => 'overview',
                    default => 'other',
                };
                \App\Support\VideoFilterStats::event('TV-Lauf', $id, $category);
                $this->error('TV-Journal '.$group.' '.$category);
                return self::FAILURE;
            }
            $result['group'] = $group;
            $result['elapsed_ms'] = (int) ((hrtime(true)-$start)/1000000);
            $this->line('TV-Journal '.json_encode($result, JSON_THROW_ON_ERROR));
            $stats = new \App\Support\VideoFilterStats;
            $stats->count('TV-Journal', $id, 'runs');
            $stats->count('TV-Lauf', $id, 'completed');
            foreach ($result['header_reasons'] ?? [] as $code => $amount) {
                $stats->count('TV-Header', $id, $code, $amount);
            }
            foreach (['headers','imported','reconstructed','elapsed_ms','overview_ms'] as $metric) {
                $stats->count('TV-Journal', $id, $metric, $result[$metric] ?? 0);
            }
            foreach (['requested','verified','written','already_present','ambiguous','unconfirmed'] as $metric) {
                $stats->count('TV-Journal', $id, $metric, $result['repair'][$metric] ?? 0);
            }
            foreach ($result['repair']['diagnostics'] ?? [] as $code => $amount) {
                $stats->count('TV-yEnc', $id, $code, $amount);
            }
            foreach ($result['legacy_results'] ?? [] as $code => $amount) {
                $stats->count('TV-Altbestand', $id, $code, $amount);
            }
            $stats->count('TV-Journal', $id, 'reserved_bytes', $result['repair']['budget']['Reservierte Bytes'] ?? 0);
            $stats->flush();
            return self::SUCCESS;
        }
        $events = Redis::connection()->lrange('de:totals:v1:'.$id, 0, 255);
        if ($this->option('original46')) {
            $this->line('TV-Puffer '.count($events));
            $events = TvConflicts::originalBatch($events);
            if ($events === null || $id !== 259) {
                $this->error('Ursprünglicher Bestand nicht nachvollziehbar. Keine Reparatur.');
                return self::FAILURE;
            }
        }
        [$records, $stats] = TvConflicts::parse($events);
        $this->line('TV-Konflikte '.json_encode($stats));
        if ($this->option('verify') && ($stats['invalid'] || $stats['events'] - $stats['exact_repeats'] !== count($records)
            || ($this->option('apply') && (string) count($records) !== (string) $this->option('expect')))) {
            $this->error('Konfliktbestand geändert oder mehrdeutig. Keine Reparatur.');
            return self::FAILURE;
        }
        if (!$records) {
            return self::SUCCESS;
        }
        $files = DB::table('binaries')->whereIn('id', array_unique(array_column($records, 0)))
            ->get(['id','name','filenumber','totalparts','currentparts'])->keyBy('id');
        $this->line('TV-Lokal '.json_encode([
            'remaining_binary_ids'=>$files->count(),
            'incomplete'=>$files->filter(static fn ($f) => $f->currentparts < $f->totalparts)->count(),
            'numbered'=>$files->filter(static fn ($f) => $f->filenumber > 0)->count(),
            'missed_parts'=>DB::table('missed_parts')->where('groups_id', $id)->whereIn('numberid', array_keys($records))->count(),
        ]));
        if (!$this->option('overview') && !$this->option('verify')) {
            return self::SUCCESS;
        }
        $client = new NNTPService;
        $client->limitWantedOverview(WantedPace::IDLE);
        $seen = $summary = $overview = [];
        $requested = 0;
        $start = hrtime(true);
        try {
            $ready = WantedPace::network(static fn () =>
                $client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) === true
                && is_array($client->selectGroup($group)));
            if (!$ready) {
                throw new \RuntimeException('NNTP');
            }
            foreach (TvConflicts::ranges($records) as $lo => $hi) {
                if (hrtime(true)-$start > 30000000000) {
                    break;
                }
                foreach ($records as $n => $_) {
                    if ($n >= $lo && $n <= $hi) {
                        $requested++;
                    }
                }
                $rows = WantedPace::network(static fn () => $client->wantedOverview("$lo-$hi"));
                if (!is_array($rows)) {
                    throw new \RuntimeException('XOVER');
                }
                foreach ($rows as $row) {
                    $n = (int) ($row['Number'] ?? 0);
                    if (isset($seen[$n])) {
                        $summary['duplicate_number'] = true;
                        continue;
                    }
                    if ($n < $lo || $n > $hi || !isset($records[$n])) {
                        continue;
                    }
                    $seen[$n] = true;
                    $overview[] = $row;
                    $subject = (string) ($row['Subject'] ?? '');
                    $reason = TvConflicts::compare($records[$n], $files[$records[$n][0]] ?? null, $subject);
                    $summary[$reason] = ($summary[$reason] ?? 0) + 1;
                    $series = GermanVideo::trackedSeries($subject);
                    if ($series && $reason !== 'overview_changed') {
                        $summary[$series] = ($summary[$series] ?? 0) + 1;
                    }
                }
            }
        } catch (\Throwable $e) {
            $summary['interrupted'] = true;
        } finally {
            $client->doQuit();
        }
        $this->line('TV-Header '.json_encode(['requested'=>$requested,'returned'=>count($seen),
            'not_requested'=>count($records)-$requested] + $summary));
        if ($this->option('verify')) {
            if (isset($summary['interrupted']) || isset($summary['duplicate_number'])
                || ($summary['same_file_number_different_subject'] ?? 0) !== count($records)) {
                $this->error('Header nicht mehr eindeutig. Keine Reparatur.');
                return self::FAILURE;
            }
            $result = (new TvConflictRepair)->run(['id'=>$id, 'name'=>$group], $records, $overview, (bool) $this->option('apply'));
            $this->line('TV-yEnc '.json_encode($result, JSON_THROW_ON_ERROR));
            if ($this->option('apply') && $result['already_present'] + $result['written'] !== count($records)) {
                return self::FAILURE;
            }
        }
        return isset($summary['interrupted']) ? self::FAILURE : self::SUCCESS;
    }
}
