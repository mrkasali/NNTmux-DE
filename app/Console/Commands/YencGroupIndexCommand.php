<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CollectionFileCheckStatus;
use App\Services\Binaries\HeaderParser;
use App\Services\Yenc\PendingHeaderAudit;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\ArticlePool;
use App\Services\Yenc\CandidateReview;
use App\Services\Yenc\GroupYield;
use App\Services\Yenc\GroupSurvey;
use App\Support\GermanVideo;
use App\Services\Yenc\ParityEvidence;
use App\Services\Yenc\UploadSearch;
use App\Services\Yenc\StorageTrace;
use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\SkippedSegmentProbe;
use App\Services\YencService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

final class YencGroupIndexCommand extends Command
{
    private ?ParityEvidence $parity = null;

    protected $signature = 'nntmux:yenc-index {--limit=512} {--mib=512} {--report} {--audit} {--workers=1} {--daily-mib=0} {--trace} {--patterns} {--headers-only} {--worker} {--review=} {--survey}';

    protected $description = 'Build a resumable metadata-only u4e index and compare against pending files';

    public function handle(YencService $decoder): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $mib = filter_var($this->option('mib'), FILTER_VALIDATE_INT);
        $width = filter_var($this->option('workers'), FILTER_VALIDATE_INT);
        $daily = filter_var($this->option('daily-mib'), FILTER_VALIDATE_INT);
        if (($this->option('headers-only') || $this->option('patterns')) && ! $this->option('trace')) {
            $this->error('Use --trace with --patterns or --headers-only.');

            return self::FAILURE;
        }
        if ($width < 1 || $width > 4 || $daily === false || ($daily !== 0 && $daily < 4) || $daily > 65536) {
            $this->error('Workers 1..4, daily MiB 0 or 4..65536.');

            return self::FAILURE;
        }
        if (! config('nntmux.german_video_only') || $limit < 1 || $limit > 50000 || $mib < 4 || $mib > 65536) {
            $this->error('Requires strict DE, 1..50000 articles and 4..65536 MiB.');

            return self::FAILURE;
        }
        $review = (string) $this->option('review');
        if ($review !== '' && ! preg_match('/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,31}$/D', $review)) {
            $this->error('Provide up to 32 binary IDs.');

            return self::FAILURE;
        }
        if ($review !== '' && $this->option('headers-only')) {
            $this->error('Use --report with --review for an offline comparison.');

            return self::FAILURE;
        }
        if ($review !== '' || $this->option('survey')) {
            $this->line('Gruppenvergleich 7 UTC-Kalendertage einschliesslich heute');
            foreach (GroupYield::collect() as $row) {
                $this->line('Gruppe '.json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }
        if ($this->option('survey')) {
            if ($this->option('report')) {
                return self::SUCCESS;
            }
            $client = $this->client();
            if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
                $this->error('NNTP connection failed.');

                return self::FAILURE;
            }
            try {
                $catalog = $client->getGroups();
                if (! is_array($catalog)) {
                    $this->error('No provider catalog.');

                    return self::FAILURE;
                }
                $active = DB::table('usenet_groups')->where('active', 1)->orWhere('backfill', 1)->pluck('name')->all();
                $names = GroupSurvey::candidates($catalog, $active);
                $this->line('Filter=strikt. Nur Headerhinweise, keine Freischaltung. Gruppen: '.count($names));
                $ok = 0;
                foreach ($names as $name) {
                    try {
                        $sample = GroupSurvey::sample($client, $name);
                    } catch (\Exception) {
                        $sample = ['state' => 'error'];
                    }
                    $ok += (int) ($sample['state'] === 'ok');
                    $this->line('Probe '.$name.' '.json_encode($sample));
                }

                return $ok ? self::SUCCESS : self::FAILURE;
            } finally {
                $client->doQuit();
            }
        }
        if ($this->option('report') && $review === '' && ! $this->option('worker')) {
            foreach (GroupYield::seriesReport() as $row) {
                $this->line('Serie '.json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }
        $group = DB::table('usenet_groups')->where('name', 'alt.binaries.u4e')->where('active', 1)->first();
        if (! $group || $group->first_record < 1 || $group->last_record < $group->first_record) {
            $this->error('u4e not active or no indexed range.');

            return self::FAILURE;
        }
        if ($this->option('worker')) {
            return $this->worker($group, $decoder);
        }
        $dir = storage_path('app/private/yenc-index');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return self::FAILURE;
        }
        $path = $dir.'/u4e-v1.sqlite';
        $lock = fopen($path.'.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Index locked.');

            return self::FAILURE;
        }
        try {
            $db = new PDO('sqlite:'.$path);
            $index = new GroupMetadataIndex($db, $decoder);
            $this->parity = ($this->option('patterns') || $review !== '') ? new ParityEvidence($db, $decoder) : null;
            $this->line("u4e Filter=strikt Bereich=$group->first_record..$group->last_record");
            $remaining = $daily === 0 ? $mib * 1048576 : $daily * 1048576 - $index->usedToday();
            $ok = true;
            if (! $this->option('report') && ($remaining > 0 || $this->option('audit') || $this->option('trace'))) {
                $index->pending($this->pendingQuery($group)->select(['p.messageid', 'p.binaries_id', 'p.partnumber', 'b.totalparts', 'p.number', 'b.currentparts'])->cursor());
                $ok = $this->scan($group, $index, $limit, max(0, min($remaining, $mib * 1048576)), $width);
            }
            if ($remaining <= 0) {
                $this->line('Stop: Tagesbudget');
            }
            $this->line('UTC '.json_encode(['charged_bytes' => $index->usedToday(), 'daily_mib' => $daily]));
            $index->pending($this->pendingQuery($group)->select(['p.messageid', 'p.binaries_id', 'p.partnumber', 'b.totalparts', 'p.number', 'b.currentparts'])->cursor());
            $report = $index->report();
            if ($this->parity) {
                $evidence = $this->parity->report($index->almostComplete((int) $group->first_record, (int) $group->last_record), $index->verifiedSingle());
                foreach ($evidence['files'] as $owner => $file) {
                    if ($review !== '') {
                        continue;
                    }
                    $this->line("Datei $owner ".json_encode($file));
                }
                unset($evidence['files']);
                $this->line('PAR2 '.json_encode($evidence));
            }
            $this->line('Bestand '.json_encode($index->distribution()));
            $this->line('Index '.json_encode($report));
            $this->line('Nur Metadaten. Keine Releases, NZBs oder Zuordnungen geaendert.');

            return $ok ? self::SUCCESS : self::FAILURE;
        } finally {
            fclose($lock);
        }
    }

    private function pendingQuery(object $group): \Illuminate\Database\Query\Builder
    {
        return DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->join('parts as p', 'p.binaries_id', '=', 'b.id')
            ->where('c.groups_id', $group->id)->where('c.filecheck', CollectionFileCheckStatus::PendingCompletion->value)
            ->where(fn ($q) => $q->whereNull('c.releases_id')->orWhere('c.releases_id', 0))
            ->where('b.totalparts', '>', 1)->whereColumn('b.currentparts', '<', 'b.totalparts');
    }

    private function client(): NNTPService
    {
        return new class extends NNTPService
        {
            public function rawArticle(string $id): ?string
            {
                $body = $this->_getMessageByMessageID($id, true);

                return is_string($body) ? $body : null;
            }
        };
    }

    private function retrieve(NNTPService $client, GroupMetadataIndex $index, string $id, bool $par = false): array
    {
        $body = $client->rawArticle($id);
        if ($par && $body !== null) {
            $this->parity?->observe($id, $body);
        }

        return ['mid' => hash('sha256', $id), 'bytes' => $body === null ? 0 : strlen($body),
            'entry' => $body === null ? null : $index->metadata($body)];
    }

    private function worker(object $group, YencService $decoder): int
    {
        $client = $this->client();
        if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            return self::FAILURE;
        }
        try {
            if (! is_array($client->selectGroup($group->name))) {
                return self::FAILURE;
            }
            $index = new GroupMetadataIndex(new PDO('sqlite::memory:'), $decoder);
            while (($line = fgets(STDIN, 2048)) !== false) {
                $id = base64_decode(trim($line), true);
                if (! $id || ! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id)) {
                    return self::FAILURE;
                }
                fwrite(STDOUT, json_encode($this->retrieve($client, $index, $id), JSON_THROW_ON_ERROR)."\n");
                fflush(STDOUT);
            }

            return self::SUCCESS;
        } finally {
            $client->doQuit();
        }
    }

    private function scan(object $group, GroupMetadataIndex $index, int $limit, int $budget, int $width): bool
    {
        $client = $this->client();
        if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            $this->error('NNTP connection failed.');

            return false;
        }
        $stats = ['attempts' => 0, 'cached' => 0, 'valid' => 0, 'unusable' => 0, 'unavailable' => 0, 'skipped' => 0];
        $pool = new ArticlePool($width, [PHP_BINARY, base_path('artisan'), 'nntmux:yenc-index', '--worker', '--no-interaction', '--no-ansi']);
        $stats += ['near_targets' => 0, 'name_targets' => 0, 'pending_targets' => 0, 'workers' => $width];
        $bytes = $errors = $charged = 0;
        $progress = 25;
        $trace = $this->option('trace') ? new StorageTrace(new HeaderParser) : null;
        $audit = ($trace || $this->option('audit')) ? new PendingHeaderAudit(new HeaderParser) : null;
        try {
            $info = $client->selectGroup($group->name);
            if (! is_array($info) || ! isset($info['first'], $info['last'])) {
                $this->error('Cannot select u4e.');

                return false;
            }
            if ($this->option('review')) {
                $ids = array_unique(array_map('intval', explode(',', $this->option('review'))));
                (new CandidateReview($index, $this->parity, $budget, $limit))
                    ->run($client, (int) $group->id, $ids, fn ($line) => $this->line($line));

                return true;
            }
            $first = max((int) $group->first_record, (int) $info['first']);
            $last = min((int) $group->last_record, (int) $info['last']);
            if ($first > $last) {
                $this->error('No overlap between provider and local range.');

                return false;
            }
            $search = $this->parity ? new UploadSearch(new HeaderParser) : null;
            if ($search) {
                $owners = array_unique(array_column($index->almostComplete($first, $last), 'binary_id'));
                foreach (DB::table('parts')->whereIn('binaries_id', $owners)->select('messageid')->cursor() as $part) {
                    $search->seed($part->messageid);
                }
            }
            if ($search && $owners) {
                $related = DB::table('binaries as a')->join('binaries as b', 'a.collections_id', '=', 'b.collections_id')
                    ->join('parts as p', 'p.binaries_id', '=', 'b.id')
                    ->whereIn('a.id', $owners)->where('b.name', 'like', '%.par2%')
                    ->whereBetween('p.number', [$first, $last])->select(['p.number', 'p.messageid', 'p.size', 'b.name'])
                    ->distinct()->orderBy('p.number')->limit(256)->cursor();
                foreach ($related as $part) {
                    $search->consider([['Number' => $part->number, 'Message-ID' => $part->messageid,
                        'Bytes' => $part->size, 'Subject' => $part->name]], $group->name, null, []);
                }
            }
            if ($trace) {
                $this->line('Gruppe '.json_encode($trace->overview($client, $index, $group->name, $first, $last, $search)));
                $replay = $index->replayAnchors($first, $last);
                foreach ($replay as $prior) {
                    $low = max($first, $prior['num'] - 32);
                    $top = min($last, $prior['num'] + 32);
                    $rows = $client->getXOVER("$low-$top");
                    if (! is_array($rows)) {
                        $this->error('Replay XOVER failed.');

                        return false;
                    }
                    $existing = DB::table('parts')->whereBetween('number', [$low, $top])->pluck('messageid')
                        ->mapWithKeys(static fn ($id) => [trim($id, '<> ') => true])->all();
                    $trace->observe($rows, $existing, $group->name);
                }
                $this->line('Speicher '.json_encode(['replay_windows' => count($replay)] + $trace->report((int) $group->id)));
            }
            $anchor = (int) $this->pendingQuery($group)->whereBetween('p.number', [$first, $last])->max('p.number');
            $high = min($last, $index->cursor($anchor ? min($last, $anchor + 128) : $last));
            if ($high < $first) {
                $high = $last;
            }
            if ($audit) {
                $targets = [];
                $local = [];
                $ranking = [];
                $weight = 64;
                $anchors = $trace ? $index->almostComplete($first, $last) : $index->anchors($first, $last);
                if ($trace) {
                    $this->line('Einzelluecken '.count(array_unique(array_column($anchors, 'binary_id'))));
                }
                $seenOwners = [];
                foreach ($anchors as $anchorRow) {
                    $center = (int) $anchorRow['num'];
                    $owner = (int) $anchorRow['binary_id'];
                    $predicted = $search ? UploadSearch::predict($index->slots($owner), $anchorRow['gap']) : null;
                    $radius = $search ? min(512, max(128, abs(($predicted ?? $center) - $center) + 32)) : ($trace ? 128 : 32);
                    $low = max($first, $center - $radius);
                    $top = min($last, $center + $radius);
                    $rows = $client->getXOVER("$low-$top");
                    if (! is_array($rows)) {
                        $this->error('XOVER failed during targeted audit.');

                        return false;
                    }
                    $windowRows = [];
                    foreach ($rows as $row) {
                        $number = (int) ($row['Number'] ?? 0);
                        if ($number >= $low && $number <= $top) {
                            $windowRows[$number] = $row;
                        }
                    }
                    $local += DB::table('parts')->whereBetween('number', [$low, $top])->pluck('messageid')
                        ->mapWithKeys(static fn ($id) => [trim($id, '<> ') => true])->all();
                    $scores = $audit->inspect($center, $windowRows, $index->slots($owner), $local, $group->name, $top - $low + 1, $trace ? $index : null);
                    if ($search && $scores) {
                        $search->consider($windowRows, $group->name, $predicted, $windowRows[$center]);
                        if ($predicted === null) {
                            $step = intdiv($index->overviewOffset(), 512);
                            $offset = 129 + 256 * intdiv(max(0, $step - 1), 2);
                            $edge = $center + ($step % 2 ? $offset : -$offset);
                            $start = max($first, $step % 2 ? $edge : $edge - 255);
                            $stop = min($last, $step % 2 ? $edge + 255 : $edge);
                            if ($start <= $stop) {
                                $extraRows = $client->getXOVER("$start-$stop");
                                if (! is_array($extraRows)) {
                                    $this->error('Extended overview failed.');

                                    return false;
                                }
                                $search->consider($extraRows, $group->name, null, $windowRows[$center]);
                            }
                        }
                        if ($predicted !== null && $predicted >= $first && $predicted <= $last) {
                            $search->stats['stride_predictions']++;
                            if ($predicted < $low || $predicted > $top) {
                                $extraRows = $client->getXOVER(max($first, $predicted - 32).'-'.min($last, $predicted + 32));
                                if (! is_array($extraRows)) {
                                    $this->error('Prediction overview failed.');

                                    return false;
                                }
                                $search->consider($extraRows, $group->name, $predicted, $windowRows[$center]);
                            }
                        }
                    }
                    if ($trace && $scores && ! isset($seenOwners[$owner])) {
                        $seenOwners[$owner] = true;
                        // Verify every known slot too, otherwise a complete CRC is impossible.
                        $parts = DB::table('parts')->where('binaries_id', $owner)
                            ->select(['number', 'messageid', 'size'])->cursor();
                        foreach ($parts as $part) {
                            $number = (int) $part->number;
                            if ($number < $first || $number > $last || isset($targets[$number])) {
                                continue;
                            }
                            $targets[$number] = ['Message-ID' => $part->messageid, 'Bytes' => $part->size, 'Subject' => ''];
                            $local[trim($part->messageid, '<> ')] = true;
                            $ranking[$number] = $weight * 30000 - 29000;
                        }
                    }
                    $weight--;
                    foreach ($scores as $number => $score) {
                        $targets[$number] = $windowRows[$number];
                        $ranking[$number] = max($weight * 30000 + $score, $ranking[$number] ?? 0);
                    }
                }
                if ($search) {
                    $hits = $search->candidates($index, $this->parity);
                    $this->line('Muster '.json_encode($search->stats + ['selected' => count($hits)]));
                    $local += DB::table('parts')->whereIn('number', array_keys($hits))->pluck('messageid')
                        ->mapWithKeys(static fn ($id) => [trim($id, '<> ') => true])->all();
                    $priority = 3000000;
                    foreach ($hits as $number => $row) {
                        $targets[$number] = $row;
                        $ranking[$number] = $priority--;
                    }
                }
                if (! $trace && isset($owner)) {
                    $index->advanceAudit($owner);
                }
                if ($this->option('headers-only')) {
                    return true;
                }
                arsort($ranking, SORT_NUMERIC);
                $targets = array_replace($ranking, $targets);
            }
            $deferred = $audit ? [] : array_fill_keys($index->parityMembers(), true);
            $stats += ['auxiliary_deferred' => 0, 'unrelated_deferred' => 0];
            // Limit overview work too, including a pass over an already cached range.
            for ($window = 0; $high >= $first && $window < 512; $window++) {
                if ($audit) {
                    $map = $targets;
                } else {
                    $low = max($first, $high - 511);
                    $map = [];
                    $rows = $client->getXOVER("$low-$high");
                    if (! is_array($rows)) {
                        $this->error("XOVER failed $low-$high. Retry from last checkpoint.");

                        return false;
                    }
                    foreach ($rows as $row) {
                        $n = (int) ($row['Number'] ?? 0);
                        if ($n >= $low && $n <= $high) {
                            $map[$n] = $row;
                        }
                    }
                    krsort($map, SORT_NUMERIC);
                    $local = DB::table('parts')->whereBetween('number', [$low, $high])->pluck('messageid')
                        ->mapWithKeys(static fn ($id) => [trim($id, '<> ') => true])->all();
                }
                $queue = [];
                $near = [];
                foreach ($map as $n => $row) {
                    $id = trim((string) ($row['Message-ID'] ?? ''), '<> ');
                    $size = (int) ($row['Bytes'] ?? $row[':bytes'] ?? 0);
                    if (strlen($id) > 1024 || ! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id) || $size < 1 || $size > 4194304) {
                        $stats['skipped']++;
                        continue;
                    }
                    $subject = $row['Subject'] ?? '';
                    if (! $audit && (isset($deferred[hash('sha256', $id)]) || UploadSearch::parity($subject) || GermanVideo::auxiliary($subject))) {
                        $stats['auxiliary_deferred']++;
                        continue;
                    }
                    $priority = $index->priority($id, $subject);
                    if ($priority === 2) {
                        for ($j = $n - 8; $j <= $n + 8; $j++) {
                            $near[$j] = true;
                        }
                    }
                    $par = $search && UploadSearch::parity($subject);
                    if ($par ? $this->parity->seen($id) : $index->known($id)) {
                        $stats['cached']++;
                        continue;
                    }
                    $queue[$id] = ['par' => $par, 'id' => $id, 'n' => $n, 'size' => $size, 'priority' => $priority,
                        'counterless' => ! isset($local[$id]) && SkippedSegmentProbe::noCounter($subject)];
                }
                foreach ($queue as $key => $candidate) {
                    if ($candidate['priority'] === 0 && isset($near[$candidate['n']])) {
                        $queue[$key]['priority'] = 1;
                    } elseif (! $audit && $candidate['priority'] === 0
                        && ! preg_match('/\.(?:mkv|avi|mp4|m2ts|rar|[r-z]\d\d|7z|zip|iso|\d{3})\b/i', $map[$candidate['n']]['Subject'] ?? '')) {
                        unset($queue[$key]);
                        $stats['unrelated_deferred']++;
                    }
                }
                // The audit already orders each anchor with its closest candidates.
                if ($audit) {
                    $queue = array_values($queue);
                } else {
                    usort($queue, static fn ($a, $b) => $b['priority'] <=> $a['priority']);
                }
                $pos = 0;
                while ($pos < count($queue)) {
                    $batch = [];
                    $reserve = 0;
                    while (isset($queue[$pos]) && count($batch) < $width && $stats['attempts'] + count($batch) < $limit) {
                        $item = $queue[$pos];
                        // PAR2 packets stay in the parent and never cross worker pipes.
                        if ($batch && $item['par']) {
                            break;
                        }
                        if ($charged + $reserve + $item['size'] > $budget) {
                            break;
                        }
                        $reserve += $item['size'];
                        $batch[] = $item;
                        $pos++;
                    }
                    if (! $batch) {
                        if (! $audit) {
                            $index->checkpoint($high);
                        }
                        $this->line($stats['attempts'] >= $limit ? 'Stop: Artikelgrenze' : 'Stop: Datenbudget');

                        return true;
                    }
                    $index->charge($reserve);
                    $charged += $reserve;
                    $stats['attempts'] += count($batch);
                    $results = $pool->fetch(array_column($batch, 'id'), fn ($id) => $this->retrieve($client, $index, $id, $batch[0]['par']));
                    $failed = false;
                    foreach ($batch as $i => $item) {
                        $result = $results[$i];
                        $bytes += $result['bytes'];
                        $extra = $result['bytes'] - $item['size'];
                        if ($extra > 0) {
                            $index->charge($extra);
                            $charged += $extra;
                        }
                        $stats['near_targets'] += (int) ($item['priority'] === 1);
                        $stats['name_targets'] += (int) ($item['priority'] === 3);
                        $stats['pending_targets'] += (int) ($item['priority'] === 2);
                        if (! $result['bytes']) {
                            $stats['unavailable']++;
                            $failed = ++$errors >= 5 || $failed;
                            continue;
                        }
                        $errors = 0;
                        $stats[$index->storeMetadata($item['id'], $item['n'], $item['counterless'], $result['entry'])]++;
                    }
                    if ($failed) {
                        $this->error('Repeated failed requests. Retry from last checkpoint.');

                        return false;
                    }
                    if ($stats['attempts'] >= $progress) {
                        $this->line(sprintf('BODY %d/%d | %.1f/%.1f MiB | valid=%d | window=%d',
                            $stats['attempts'], $limit, $charged / 1048576, $budget / 1048576, $stats['valid'], $high));
                        $progress += 25;
                    }
                }
                if ($audit) {
                    return true;
                }
                $high = $low - 1;
                $index->checkpoint($high);
            }
            if ($high < $first) {
                $this->line('Unteres Bereichsende erreicht. Naechster Lauf beginnt am oberen Ende.');
            }

            return true;
        } finally {
            $pool->close();
            if ($audit) {
                $this->line('Header '.json_encode($audit->report($index)));
            }
            if (! $this->option('review')) {
                $this->line('Lauf '.json_encode($stats + ['MiB' => round($bytes / 1048576), 'next' => $index->cursor((int) $group->last_record)]));
            }
            $client->doQuit();
        }
    }
}
