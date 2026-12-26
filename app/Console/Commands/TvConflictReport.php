<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Binaries\WantedPace;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\TvConflicts;
use App\Support\GermanVideo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

final class TvConflictReport extends Command
{
    protected $signature = 'de:tv-konflikte {--overview : Mit aktuellen Headern vergleichen}';
    protected $description = 'Segmentkonflikte in tv.deutsch nur lesen und zusammenfassen';

    public function handle(): int
    {
        $group = 'alt.binaries.tv.deutsch';
        if (!config('nntmux.german_video_only')) {
            return self::FAILURE;
        }
        $id = (int) DB::table('usenet_groups')->where('name', $group)->where('active', 1)->value('id');
        if (!$id) {
            return self::FAILURE;
        }
        [$records, $stats] = TvConflicts::parse(Redis::connection()->lrange('de:totals:v1:'.$id, 0, 255));
        $this->line('TV-Konflikte '.json_encode($stats));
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
        if (!$this->option('overview')) {
            return self::SUCCESS;
        }
        $client = new NNTPService;
        $client->limitWantedOverview(WantedPace::IDLE);
        $seen = $summary = [];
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
                    if ($n < $lo || $n > $hi || !isset($records[$n]) || isset($seen[$n])) {
                        continue;
                    }
                    $seen[$n] = true;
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
        return isset($summary['interrupted']) ? self::FAILURE : self::SUCCESS;
    }
}
