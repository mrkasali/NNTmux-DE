<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CollectionFileCheckStatus;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\GroupMetadataIndex;
use App\Services\Yenc\SkippedSegmentProbe;
use App\Services\YencService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;

final class YencGroupIndexCommand extends Command
{
    protected $signature = 'nntmux:yenc-index {--limit=512} {--mib=512} {--report}';

    protected $description = 'Build a resumable metadata-only u4e index and compare against pending files';

    public function handle(YencService $decoder): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        $mib = filter_var($this->option('mib'), FILTER_VALIDATE_INT);
        if (! config('nntmux.german_video_only') || $limit < 1 || $limit > 50000 || $mib < 4 || $mib > 65536) {
            $this->error('Requires strict DE, 1..50000 articles and 4..65536 MiB.');

            return self::FAILURE;
        }
        $group = DB::table('usenet_groups')->where('name', 'alt.binaries.u4e')->where('active', 1)->first();
        if (! $group || $group->first_record < 1 || $group->last_record < $group->first_record) {
            $this->error('u4e not active or no indexed range.');

            return self::FAILURE;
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
            $index = new GroupMetadataIndex(new PDO('sqlite:'.$path), $decoder);
            $this->line("u4e Filter=strikt Bereich=$group->first_record..$group->last_record");
            $ok = $this->option('report') || $this->scan($group, $index, $limit, $mib * 1048576);
            $index->pending($this->pendingQuery($group)->select(['p.messageid', 'p.binaries_id', 'p.partnumber', 'b.totalparts'])->cursor());
            $this->line('Index '.json_encode($index->report()));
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

    private function scan(object $group, GroupMetadataIndex $index, int $limit, int $budget): bool
    {
        $client = new class extends NNTPService
        {
            public function rawArticle(string $id): ?string
            {
                $body = $this->_getMessageByMessageID($id, true);

                return is_string($body) ? $body : null;
            }
        };
        if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            $this->error('NNTP connection failed.');

            return false;
        }
        $stats = ['attempts' => 0, 'cached' => 0, 'valid' => 0, 'unusable' => 0, 'unavailable' => 0, 'skipped' => 0];
        $bytes = $errors = 0;
        try {
            $info = $client->selectGroup($group->name);
            if (! is_array($info) || ! isset($info['first'], $info['last'])) {
                $this->error('Cannot select u4e.');

                return false;
            }
            $first = max((int) $group->first_record, (int) $info['first']);
            $last = min((int) $group->last_record, (int) $info['last']);
            if ($first > $last) {
                $this->error('No overlap between provider and local range.');

                return false;
            }
            $anchor = (int) $this->pendingQuery($group)->whereBetween('p.number', [$first, $last])->max('p.number');
            $high = min($last, $index->cursor($anchor ? min($last, $anchor + 128) : $last));
            if ($high < $first) {
                $high = $last;
            }
            // Limit overview work too, including a pass over an already cached range.
            for ($window = 0; $high >= $first && $window < 512; $window++) {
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
                foreach ($map as $n => $row) {
                    $id = trim((string) ($row['Message-ID'] ?? ''), '<> ');
                    $size = (int) ($row['Bytes'] ?? $row[':bytes'] ?? 0);
                    if (! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id) || $size < 1 || $size > 4194304) {
                        $stats['skipped']++;
                        continue;
                    }
                    if ($index->known($id)) {
                        $stats['cached']++;
                        continue;
                    }
                    if ($stats['attempts'] >= $limit || $bytes + $size > $budget) {
                        $index->checkpoint($n);

                        return true;
                    }
                    $stats['attempts']++;
                    $raw = $client->rawArticle($id);
                    if ($raw === null) {
                        $stats['unavailable']++;
                        if (++$errors >= 5) {
                            $this->error('Five consecutive failed requests. Retry from last checkpoint.');

                            return false;
                        }
                        continue;
                    }
                    $errors = 0;
                    $bytes += strlen($raw);
                    $counterless = ! isset($local[$id]) && SkippedSegmentProbe::noCounter($row['Subject'] ?? '');
                    $stats[$index->record($id, $n, $counterless, $raw)]++;
                    unset($raw);
                    if ($stats['attempts'] % 100 === 0) {
                        $this->line('BODY '.$stats['attempts'].' / '.$limit);
                    }
                }
                $high = $low - 1;
                $index->checkpoint($high);
            }
            if ($high < $first) {
                $this->line('Unteres Bereichsende erreicht. Naechster Lauf beginnt am oberen Ende.');
            }

            return true;
        } finally {
            $this->line('Lauf '.json_encode($stats + ['MiB' => round($bytes / 1048576), 'next' => $index->cursor((int) $group->last_record)]));
            $client->doQuit();
        }
    }
}
