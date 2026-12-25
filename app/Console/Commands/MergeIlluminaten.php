<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CollectionFileCheckStatus as Status;
use App\Services\Binaries\BinaryHandler;
use App\Services\Binaries\CollectionHandler;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\ArticleFrame;
use App\Services\Yenc\SegmentProof;
use App\Services\YencService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MergeIlluminaten extends Command
{
    protected $signature = 'de:merge-segments {--apply} {--original}';

    protected $description = 'Check split illuminaten files, require whole-file evidence before moving parts';

    private const ORIGINAL = [
        '143795+143975', '59886+59942', '22449+22609', '125440+125480',
        '144049+144124', '59887+59943', '144179+144196', '22447+22617',
        '22448+22608', '132844+132887+132901',
    ];

    private int $left = 536870912;

    private NNTPService $client;

    public function handle(YencService $decoder): int
    {
        if (! config('nntmux.german_video_only')) {
            $this->error('Strict filter required');
            return self::FAILURE;
        }
        $group = DB::table('usenet_groups')->where('name', 'alt.binaries.illuminaten')->where('active', 1)->firstOrFail();
        $sets = [];
        foreach (DB::table('binaries as b')->join('collections as c', 'c.id', '=', 'b.collections_id')
            ->where('c.groups_id', $group->id)->whereColumn('b.currentparts', '<', 'b.totalparts')
            ->whereBetween('b.totalparts', [2, 256])->where('b.currentparts', '>', 0)->where('b.name', '<>', '')
            ->orderBy('b.id')->select('b.id', 'b.name', 'b.totalparts', 'b.filenumber', 'b.collections_id')->cursor() as $row) {
            $sets[serialize([$row->name, $row->totalparts, $row->filenumber])][] = $row;
        }
        $jobs = [];
        foreach ($sets as $rows) {
            $label = implode('+', array_column($rows, 'id'));
            if (count($rows) >= 2 && count($rows) <= 32 && (! $this->option('original') || in_array($label, self::ORIGINAL, true))) {
                $jobs[$label] = $rows;
            }
        }
        unset($sets);
        $this->line('strict=on candidates='.count($jobs));
        if ($this->option('original')) {
            foreach (array_diff(self::ORIGINAL, array_keys($jobs)) as $label) {
                $this->line("$label changed-or-missing");
            }
        }
        if (! $jobs) {
            return self::SUCCESS;
        }
        $this->client = new class extends NNTPService {
            public function fetchBody(string $id): mixed
            {
                return $this->_getMessageByMessageID($id, true);
            }
        };
        if ($this->client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            return self::FAILURE;
        }
        try {
            if (! is_array($this->client->selectGroup($group->name))) {
                return self::FAILURE;
            }
            if (! $this->option('original')) {
                krsort($jobs, SORT_NATURAL);
            }
            foreach (array_slice($jobs, 0, 40, true) as $label => $rows) {
                try {
                    $cids = array_unique(array_column($rows, 'collections_id'));
                    $ids = array_column($rows, 'id');
                    $state = $this->snapshot($cids, $ids, (int) $group->id);
                    [, $files, $parts, $references] = $state;
                    $proof = new SegmentProof($this->articles($parts), (int) $files[0]->totalparts, $decoder);
                    $this->companions($references, $proof, $decoder);
                    if (! $proof->sources()) {
                        $this->line("$label held: no whole checksum");
                        continue;
                    }
                    $result = 'verified';
                    if ($this->option('apply')) {
                        DB::transaction(function () use ($state, $cids, $ids, $group) {
                            if (serialize($this->snapshot($cids, $ids, (int) $group->id, true)) !== serialize($state)) {
                                throw new RuntimeException('changed');
                            }
                            $this->move($state);
                        });
                        $result = 'merged';
                    }
                    $this->line("$label $result ".implode(',', $proof->sources()));
                } catch (\Illuminate\Database\QueryException $e) {
                    throw $e;
                } catch (RuntimeException $e) {
                    $this->line("$label held: ".$e->getMessage());
                    if ($e->getMessage() === 'budget') {
                        break;
                    }
                }
            }
        } finally {
            $this->client->doQuit();
        }
        $this->line('bodyBytes='.(536870912 - $this->left));
        return self::SUCCESS;
    }

    private function snapshot(array $cids, array $ids, int $group, bool $lock = false): array
    {
        $read = static fn ($query) => ($lock ? $query->lockForUpdate() : $query)->get()->all();
        $collections = $read(DB::table('collections')->whereIn('id', $cids)->where('groups_id', $group)
            ->whereIn('filecheck', [Status::Default->value, Status::PendingCompletion->value])
            ->where(fn ($q) => $q->whereNull('releases_id')->orWhere('releases_id', 0))->orderBy('id'));
        SegmentProof::checkCollections($collections, count($ids));
        $files = $read(DB::table('binaries')->whereIn('collections_id', $cids)->whereIn('id', $ids)->orderBy('id'));
        $parts = $read(DB::table('parts')->whereIn('binaries_id', $ids)->orderBy('partnumber'));
        $total = count($parts);
        if (count($files) !== count($ids) || $total < 2 || $total > 256
            || array_map('intval', array_column($parts, 'partnumber')) !== range(1, $total)
            || count(array_unique(array_column($parts, 'number'))) !== $total) {
            throw new RuntimeException('coverage');
        }
        $counts = array_count_values(array_column($parts, 'binaries_id'));
        foreach ($files as $file) {
            if ($file->name !== $files[0]->name || $file->filenumber !== $files[0]->filenumber
                || (int) $file->totalparts !== $total || empty($counts[$file->id])
                || (int) $file->currentparts !== $counts[$file->id] || $file->partcheck) {
                throw new RuntimeException('binary metadata');
            }
        }
        $refs = $read(DB::table('binaries')->whereIn('collections_id', $cids)->whereNotIn('id', $ids)
            ->whereColumn('currentparts', 'totalparts')->whereBetween('totalparts', [1, 128])
            ->where(fn ($q) => $q->where('name', 'like', '%.sfv%')->orWhere('name', 'like', '%.par2%'))
            ->orderBy('id')->limit(17));
        if (count($refs) > 16) {
            throw new RuntimeException('too many references');
        }
        $references = [];
        foreach ($refs as $ref) {
            $segments = $read(DB::table('parts')->where('binaries_id', $ref->id)->orderBy('partnumber'));
            if (array_map('intval', array_column($segments, 'partnumber')) !== range(1, (int) $ref->totalparts)) {
                throw new RuntimeException('reference parts');
            }
            $references[$ref->id] = $segments;
        }
        return [$collections, $files, $parts, $references];
    }

    private function articles(array $parts): \Generator
    {
        $seen = [];
        foreach ($parts as $p) {
            $id = trim($p->messageid, '<> ');
            if (! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id) || isset($seen[$id]) || $p->size < 1) {
                throw new RuntimeException('invalid article');
            }
            $seen[$id] = true;
            if ($this->left < max(4194304, 2 * $p->size)) {
                throw new RuntimeException('budget');
            }
            $raw = $this->client->fetchBody($id);
            if (! is_string($raw) || $raw === '') {
                throw new RuntimeException('missing article');
            }
            $this->left -= strlen($raw);
            if ($this->left < 0) {
                throw new RuntimeException('budget');
            }
            yield $raw;
        }
    }

    private function companions(array $references, SegmentProof $proof, YencService $decoder): void
    {
        foreach ($references as $parts) {
            $data = '';
            $name = null;
            $size = null;
            $checks = [];
            foreach ($this->articles($parts) as $index => $raw) {
                $frame = ArticleFrame::parse($raw);
                $chunk = $decoder->decode($raw);
                $name ??= $frame->header['name'] ?? '';
                $size ??= (int) ($frame->header['size'] ?? 0);
                if (! $frame || ! is_string($chunk) || $size > 16777216 || $name !== $frame->header['name']
                    || $size !== (int) $frame->header['size'] || (int) ($frame->part['begin'] ?? 1) !== strlen($data) + 1
                    || (int) ($frame->header['part'] ?? 1) !== (int) $parts[$index]->partnumber
                    || (int) ($frame->header['total'] ?? count($parts)) !== count($parts)) {
                    throw new RuntimeException('reference integrity');
                }
                $data .= $chunk;
                if (isset($frame->trailer['crc32'])) {
                    $checks[] = strtolower($frame->trailer['crc32']);
                }
            }
            if (strlen($data) !== $size || (! $checks && count($parts) === 1) || array_diff($checks, [hash('crc32b', $data)])) {
                throw new RuntimeException('reference checksum');
            }
            $proof->evidence($name, $data);
        }
    }

    private function move(array $state): void
    {
        [$collections, $files, $parts] = $state;
        $target = $parts[0]->binaries_id;
        $donors = array_diff(array_column($files, 'id'), [$target]);
        $cids = array_column($collections, 'id');
        $count = DB::table('parts')->whereIn('binaries_id', $donors)->update(['binaries_id' => $target]);
        if ($count !== count(array_filter($parts, fn ($p) => $p->binaries_id !== $target))
            || DB::table('parts')->whereIn('binaries_id', $donors)->exists()
            || DB::table('parts')->where('binaries_id', $target)->count() !== count($parts)
            || DB::table('binaries')->whereIn('id', $donors)->delete() !== count($donors)
            || ! (new BinaryHandler)->refreshAggregates([(int) $target])) {
            throw new RuntimeException('move failed');
        }
        $remaining = DB::table('binaries')->whereIn('collections_id', $cids)->distinct()->pluck('collections_id')->all();
        DB::table('collections')->whereIn('id', array_diff($cids, $remaining))->update(['filecheck' => Status::Delete->value, 'filesize' => 0]);
        if (! (new CollectionHandler)->refreshAggregates($remaining)) {
            throw new RuntimeException('refresh failed');
        }
    }
}
