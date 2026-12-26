<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\{CrossPostOwnership, HeaderParser, PartHandler, WantedPace};
use App\Services\CollectionsCleaningService;
use App\Services\NNTP\NNTPService;
use App\Support\SubjectFileCounter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Redis, Schema};

/** Numeric evidence only. No raw headers, message IDs, posters or bodies. */
final class ConflictJournal
{
    public const GROUP = 'alt.binaries.tv.deutsch';
    private const TABLE = 'de_segment_conflicts';
    private const CURSOR = 'de_segment_replay';

    public static function install(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, static function (Blueprint $t) {
                $t->id();
                foreach (['gid','article','source_id','stored','slot','incoming'] as $col) {
                    $t->unsignedBigInteger($col);
                }
                $t->string('origin', 12);
                $t->string('state', 16)->default('pending');
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['gid','article','source_id','stored','slot','incoming'], 'de_segment_identity');
                $t->index(['gid','state','attempts','id'], 'de_segment_queue');
            });
        }
        if (!Schema::hasTable(self::CURSOR)) {
            Schema::create(self::CURSOR, static function (Blueprint $t) {
                $t->unsignedBigInteger('gid')->primary();
                $t->unsignedBigInteger('low');
                $t->unsignedBigInteger('high');
                $t->unsignedBigInteger('position');
            });
        }
    }

    public static function save(int $gid, array $rows, string $origin): int
    {
        $count = 0;
        foreach (array_chunk($rows, 300) as $chunk) {
            $values = [];
            foreach ($chunk as [$article, $source, $stored, $slot, $incoming]) {
                if (min($gid, $article, $source, $stored, $slot) <= 0 || $slot > $incoming || $incoming === $stored) {
                    throw new \LogicException('Invalid conflict');
                }
                $values[] = ['gid'=>$gid, 'article'=>$article, 'source_id'=>$source, 'stored'=>$stored,
                    'slot'=>$slot, 'incoming'=>$incoming, 'origin'=>$origin];
            }
            $count += DB::table(self::TABLE)->insertOrIgnore($values);
        }
        return $count;
    }

    public static function window(int $low, int $high, int $position): ?array
    {
        if ($low < 1 || $position < $low || $position > $high) {
            return null;
        }
        return [max($low, $position - 999), $position];
    }

    public static function overview(array $rows, int $low, int $high): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $number = (int) ($row['Number'] ?? 0);
            if ($number < $low || $number > $high || isset($indexed[$number])) {
                throw new \UnexpectedValueException('Ambiguous overview');
            }
            $indexed[$number] = $row;
        }
        return $indexed;
    }

    /** Rebuild the same collection and numbered-file identity as normal storage.
     * Never create a collection just because a historical subject looks similar. */
    private static function find(int $gid, array $rows): array
    {
        $owner = new CrossPostOwnership;
        $cleaner = new CollectionsCleaningService;
        $keys = $numbers = $byNumber = $clean = [];
        foreach ((new HeaderParser)->parse($rows, self::GROUP)['headers'] as $header) {
            $subject = $header['matches'][1];
            $counter = SubjectFileCounter::parse($subject);
            if (($counter['filenumber'] ?? 0) < 1 || PartHandler::validationError($header) !== null
                || !$owner->isOwnedBy($header, self::GROUP)) {
                continue;
            }
            $name = $clean[$subject] ??= $cleaner->collectionsCleaner($subject, self::GROUP)['name'];
            $hash = sha1($name.$counter['totalfiles'], true);
            $keys[$hash] = $hash;
            $numbers[$counter['filenumber']] = true;
            $byNumber[(int) $header['Number']] = [$hash.':'.$counter['filenumber'], $header];
        }
        $files = [];
        foreach (array_chunk($keys, 250) as $hashes) {
            $matches = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
                ->where('c.groups_id', $gid)->whereIn('c.collectionhash', $hashes)
                ->whereIn('b.filenumber', array_keys($numbers))
                ->get(['c.collectionhash','b.id','b.name','b.filenumber','b.totalparts','b.binaryhash']);
            foreach ($matches as $file) {
                $key = $file->collectionhash.':'.$file->filenumber;
                if ($file->binaryhash === md5('file:'.$file->filenumber, true)) {
                    $files[$key] = isset($files[$key]) ? false : $file;
                }
            }
        }
        $result = [];
        foreach ($byNumber as $n => [$key, $header]) {
            $file = $files[$key] ?? null;
            if (!$file || (int) $file->totalparts < 1 || (int) $file->totalparts === (int) $header['matches'][3]) {
                continue;
            }
            $record = [(int) $file->id, (int) $file->totalparts, (int) $header['matches'][2], (int) $header['matches'][3]];
            if (TvConflicts::compare($record, $file, $header['Subject']) === 'same_file_number_different_subject') {
                $result[$n] = $record;
            }
        }
        return $result;
    }

    public static function run(int $gid, bool $initialize, bool $diagnose = false): array
    {
        if (!config('nntmux.german_video_only')) {
            throw new \LogicException('Strict filter required');
        }
        $group = DB::table('usenet_groups')->where('id', $gid)->where('active', 1)
            ->where('name', self::GROUP)->first(['first_record','last_record']);
        if (!$group || $group->first_record < 1 || $group->last_record < $group->first_record) {
            throw new \RuntimeException('Missing local coverage');
        }
        if ($initialize) {
            self::install();
            DB::table(self::CURSOR)->insertOrIgnore(['gid'=>$gid, 'low'=>$group->first_record,
                'high'=>$group->last_record, 'position'=>$group->last_record]);
        }
        $cursor = DB::table(self::CURSOR)->where('gid', $gid)->first();
        if (!$cursor) {
            throw new \RuntimeException('Journal is not initialized');
        }
        $seed = [];
        foreach (Redis::connection()->lrange('de:totals:v1:'.$gid, 0, 255) as $entry) {
            [$parsed] = TvConflicts::parse([$entry]);
            foreach ($parsed as $n => $row) {
                $seed[] = [$n, ...$row];
            }
        }
        $stats = ['imported'=>self::save($gid, $seed, 'redis'), 'reconstructed'=>0, 'headers'=>0];
        $legacy = DB::table(self::TABLE)->where('gid', $gid)->where('state', 'unverified')
            ->orderBy('id')->limit($diagnose ? RepairBatch::LIMIT : 48)->get();
        $stats['legacy_selected'] = count($legacy);
        if (!count($legacy) && ($diagnose || ($cursor->position < $cursor->low
            && !DB::table(self::TABLE)->where('gid', $gid)->where('state', 'pending')->exists()))) {
            return $stats + ['remaining_numbers'=>max(0, $cursor->position - $cursor->low + 1), 'idle'=>true];
        }
        $client = new NNTPService;
        $client->limitWantedOverview(WantedPace::IDLE);
        $fetch = static function (int $lo, int $hi) use ($client): array {
            $rows = WantedPace::network(static fn () => $client->wantedOverview("$lo-$hi"));
            if (!is_array($rows)) {
                throw new \RuntimeException('XOVER');
            }
            return self::overview($rows, $lo, $hi);
        };
        $requested = $overview = $ids = [];
        try {
            $ready = WantedPace::network(static fn () =>
                $client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) === true
                && is_array($client->selectGroup(self::GROUP)));
            if (!$ready) {
                throw new \RuntimeException('NNTP');
            }
            $start = hrtime(true);
            for ($i = 0; !$diagnose && $i < ($initialize ? 16 : 3) && hrtime(true)-$start < 30000000000; $i++) {
                $window = self::window((int) $cursor->low, (int) $cursor->high, (int) $cursor->position);
                if (!$window) {
                    break;
                }
                [$lo, $hi] = $window;
                $rows = $fetch($lo, $hi);
                if (!$rows) {
                    $stats['empty_windows'] = ($stats['empty_windows'] ?? 0) + 1;
                }
                $stats['headers'] += count($rows);
                $found = [];
                foreach (self::find($gid, $rows) as $n => $record) {
                    $found[] = [$n, ...$record];
                }
                $stats['reconstructed'] += self::save($gid, $found, 'replay');
                if (!DB::table(self::CURSOR)->where('gid', $gid)->where('position', $hi)->update(['position'=>$lo-1])) {
                    throw new \RuntimeException('Cursor changed');
                }
                $cursor->position = $lo-1;
            }
            $stats['remaining_numbers'] = max(0, $cursor->position - $cursor->low + 1);
            // Share one pass between newly ingested articles and historical work.
            $base = DB::table(self::TABLE)->where('gid', $gid)->where('state', 'pending');
            $recent = (clone $base)->where('origin', 'live')->where('attempts', 0)
                ->orderByDesc('id')->limit(32)->get();
            $queue = $diagnose ? $legacy : $legacy->concat($recent)
                ->concat($base->orderBy('attempts')->orderBy('id')->limit(68)->get())->unique('id')->values();
            $counts = DB::table(self::TABLE)->where('gid', $gid)->whereIn('article', $queue->pluck('article'))
                ->selectRaw('article, COUNT(*) AS variants')->groupBy('article')->pluck('variants','article');
            $pending = [];
            foreach ($queue as $row) {
                $n = (int) $row->article;
                if ((int) $counts[$n] !== 1) {
                    DB::table(self::TABLE)->where('id', $row->id)->update(['state'=>'ambiguous']);
                    continue;
                }
                $pending[$n] = [(int) $row->source_id, (int) $row->stored, (int) $row->slot, (int) $row->incoming];
                $ids[$n] = $row;
            }
            ksort($pending, SORT_NUMERIC);
            $ranges = TvConflicts::ranges($pending);
            if (!$diagnose && $recent->isNotEmpty()) {
                $latest = (int) $recent->first()->article;
                if (isset($pending[$latest])) {
                    $priority = [$latest=>$latest];
                    foreach ($ranges as $from => $to) {
                        if ($latest >= $from && $latest <= $to) {
                            $priority = [$from=>$to];
                            break;
                        }
                    }
                    $ranges = $priority + $ranges;
                }
            }
            foreach (array_slice($ranges, 0, $diagnose ? 16 : 5, true) as $lo => $hi) {
                $rows = $fetch($lo, $hi);
                foreach ($pending as $n => $record) {
                    if ($n >= $lo && $n <= $hi) {
                        $requested[$n] = $record;
                        if (isset($rows[$n])) {
                            $overview[$n] = $rows[$n];
                        }
                    }
                }
            }
        } finally {
            $client->doQuit();
        }

        if ($requested) {
            $current = self::find($gid, $overview);
            $eligible = array_filter($requested, static fn ($r, $n) => ($current[$n] ?? null) === $r, ARRAY_FILTER_USE_BOTH);
            $repair = new TvConflictRepair;
            if ($eligible) {
                $stats['repair'] = $repair->run(['id'=>$gid, 'name'=>self::GROUP], $eligible,
                    array_values(array_intersect_key($overview, $eligible)), true);
            }
            foreach ($requested as $n => $_) {
                $reason = $repair->results[$n] ?? (isset($overview[$n]) ? 'changed' : 'missing');
                if ($reason === 'Prueflimit') {
                    continue; // Preserve the original queue and attempt count.
                }
                $state = self::outcome($reason, (int) $ids[$n]->attempts);
                if ($ids[$n]->state === 'unverified') {
                    $label = $state['state'];
                    $stats['legacy_results'][$label] = ($stats['legacy_results'][$label] ?? 0) + 1;
                }
                DB::table(self::TABLE)->where('id', $ids[$n]->id)->update($state);
            }
        }
        $stats['states'] = DB::table(self::TABLE)->where('gid', $gid)->selectRaw('state, COUNT(*) AS amount')
            ->groupBy('state')->pluck('amount','state')->all();
        return $stats;
    }

    public static function outcome(string $reason, int $attempts): array
    {
        if ($reason === 'Prueflimit') {
            return ['state'=>'pending','attempts'=>$attempts];
        }
        if (preg_match('/\Ay_[a-z_]{1,14}\z/', $reason)) {
            return ['state'=>$reason, 'attempts'=>$attempts + 1];
        }
        $state = match ($reason) {
            'written','already_present','occupied','ambiguous','changed' => $reason,
            'Nicht eindeutig' => 'unverified',
            'Artikelgroesse unzulaessig' => 'y_oversize',
            default => $attempts < 2 ? 'pending' : 'held',
        };
        return ['state'=>$state,'attempts'=>$attempts + 1];
    }
}
