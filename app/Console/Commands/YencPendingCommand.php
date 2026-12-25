<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CollectionFileCheckStatus;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\PendingFileMatcher;
use App\Services\YencService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class YencPendingCommand extends Command
{
    protected $signature = 'nntmux:yenc-pending {--limit=128 : Maximum article requests, 1..50000}';

    protected $description = 'Read-only yEnc checks for pending u4e files across collection boundaries';

    public function handle(YencService $decoder): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 50000],
        ]);
        if (! config('nntmux.german_video_only') || ! $limit) {
            $this->error('Strict DE mode and a valid article limit are required.');

            return self::FAILURE;
        }
        $group = DB::table('usenet_groups')->where('name', 'alt.binaries.u4e')->where('active', 1)->value('id');
        if (! $group) {
            $this->error('u4e is not active.');

            return self::FAILURE;
        }
        $pending = DB::table('collections as c')->where('c.groups_id', $group)
            ->where('c.filecheck', CollectionFileCheckStatus::PendingCompletion->value)
            ->where(fn ($q) => $q->whereNull('c.releases_id')->orWhere('c.releases_id', 0));
        $files = (clone $pending)->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->where('b.totalparts', '>', 1)->whereColumn('b.currentparts', '<', 'b.totalparts');
        $articles = (clone $files)->join('parts as p', 'p.binaries_id', '=', 'b.id');
        $this->line('u4e Filter=strikt, nur Analyse. '.json_encode([
            'pending' => $pending->count(),
            'collections_with_incomplete_files' => (clone $files)->distinct()->count('c.id'),
            'stored_segments' => (clone $articles)->count(),
            'estimated_MiB_all' => round((clone $articles)->sum('p.size') / 1048576),
            'limit' => $limit,
            'TMDb_configured' => filled(config('tmdb.api_key')),
            'TVDB_configured' => filled(config('tvdb.api_key')),
        ]));
        // Materialize a bounded snapshot before network I/O. Prefer adjacent
        // articles for the sample, then stream each file in part order.
        $rows = $articles->orderByDesc('p.number')->limit($limit)->get([
            'c.fromname', 'c.id', 'p.messageid', 'p.partnumber', 'p.size', 'b.totalparts',
        ])->sortBy('partnumber', SORT_NUMERIC);
        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }
        $matcher = new PendingFileMatcher($decoder);
        $nntp = new class extends NNTPService
        {
            public function rawArticle(string $id): ?string
            {
                $body = $this->_getMessageByMessageID($id, true);

                return is_string($body) ? $body : null;
            }
        };
        $counts = $seen = $collections = [];
        $attempts = $bytes = $errors = 0;
        $inc = static function (string $key) use (&$counts): void {
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        };
        if ($nntp->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            $this->error('NNTP connection failed.');

            return self::FAILURE;
        }
        try {
            foreach ($rows as $row) {
                $id = trim($row->messageid, '<>');
                if (! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id)
                    || $row->size < 1 || $row->size > 4194304 || isset($seen[$id])) {
                    $inc('skipped_invalid_duplicate_or_oversize');

                    continue;
                }
                $seen[$id] = true;
                $attempts++;
                try {
                    $body = $nntp->rawArticle($id);
                } catch (\Throwable) {
                    $body = null;
                }
                if ($body === null) {
                    $inc('unavailable');
                    if (++$errors >= 5) {
                        break;
                    }

                    continue;
                }
                $errors = 0;
                $bytes += strlen($body);
                $collections[$row->id] = true;
                $inc($matcher->observe($body, (string) $row->fromname, (int) $row->id,
                    (int) $row->partnumber, (int) $row->totalparts));
                unset($body);
                if ($attempts % 100 === 0) {
                    $this->line("BODY $attempts / ".$rows->count());
                }
            }
        } finally {
            $nntp->doQuit();
        }
        $this->line('BODY '.json_encode(['attempts' => $attempts, 'MiB' => round($bytes / 1048576),
            'collections_read' => count($collections)] + $counts));
        $this->line('Dateien '.json_encode($matcher->report()));
        $this->line('Keine Zuordnung gespeichert. Eine vollstaendige Datei ist kein Nachweis fuer ein deutsches Release.');

        return $errors >= 5 || ! $collections ? self::FAILURE : self::SUCCESS;
    }
}
