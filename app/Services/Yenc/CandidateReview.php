<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use Illuminate\Support\Facades\DB;

final class CandidateReview
{
    private int $used = 0;
    private int $attempts = 0;

    public function __construct(private GroupMetadataIndex $index, private ParityEvidence $parity,
        private int $budget, private int $limit) {}

    public static function suffix(string $name): array
    {
        if (! preg_match('/\.([a-z0-9]{1,12})$/iD', trim($name), $m)) {
            return ['-', 'unbekannt'];
        }
        $ext = strtolower($m[1]);
        $type = match (true) {
            in_array($ext, ['mkv','avi','mp4','m4v','ts','m2ts','mov','webm','mpg','mpeg','vob'], true) => 'Video',
            (bool) preg_match('/^(?:rar|[r-z]\d\d|zip|7z|\d{3}|iso)$/D', $ext) => 'Archiv/Teil',
            $ext === 'par2' => 'PAR2',
            in_array($ext, ['sfv','srr','nfo','srt','sub','idx','ass','nzb','jpg','png','txt','md5'], true) => 'Begleitdatei',
            in_array($ext, ['mp3','flac','m4a','wav','ogg','dts','ac3'], true) => 'Audio',
            default => 'unbekannt',
        };

        return ['.'.$ext, $type];
    }

    private function fetch(object $client, object $row): ?string
    {
        $size = (int) $row->size;
        $id = trim($row->messageid, '<> ');
        if ($size <= 0 || $size > 4194304 || $this->used + $size > $this->budget || $this->attempts >= $this->limit
            || strlen($id) > 255 || ! preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id)) {
            return null;
        }
        $this->attempts++;
        $this->used += $size;
        $this->index->charge($size);
        $raw = $client->rawArticle($id);
        if ($raw !== null && strlen($raw) > $size) {
            $this->used += strlen($raw) - $size;
            $this->index->charge(strlen($raw) - $size);
        }

        return $raw;
    }

    public function run(object $client, int $group, array $ids, callable $line): void
    {
        $files = DB::table('binaries as b')->join('collections as c', 'c.id', '=', 'b.collections_id')
            ->where('c.groups_id', $group)->whereIn('b.id', $ids)
            ->get(['b.id', 'b.collections_id', 'b.totalparts'])->keyBy('id');
        foreach ($ids as $id) {
            $result = isset($files[$id]) ? 'nicht verifiziert' : 'nicht mehr in u4e';
            if (isset($files[$id])) {
                $parts = DB::table('parts')->where('binaries_id', $id)->orderBy('partnumber')->limit(3)->get();
                foreach ($parts as $part) {
                    $raw = $this->fetch($client, $part);
                    if ($raw === null || ! ($meta = $this->index->metadata($raw))
                        || $meta[2] !== (int) $part->partnumber || $meta[3] !== (int) $files[$id]->totalparts) {
                        continue;
                    }
                    $this->index->storeMetadata(trim($part->messageid, '<> '), (int) $part->number, false, $meta);
                    $result = implode(' ', self::suffix(ArticleFrame::parse($raw)->header['name']));
                    break;
                }
            }
            $line("Datei $id $result");
        }
        $volumes = DB::table('binaries')->whereIn('collections_id', $files->pluck('collections_id')->unique()->all())
            ->where('name', 'like', '%.par2%')->whereBetween('totalparts', [2, 128])
            ->whereColumn('currentparts', 'totalparts')->orderBy('totalparts')->orderBy('id')
            ->limit(128)->get(['id','totalparts']);
        $ok = $failed = 0;
        foreach ($volumes as $volume) {
            $parts = DB::table('parts')->where('binaries_id', $volume->id)->orderBy('partnumber')
                ->limit(129)->get(['messageid','size']);
            if ($parts->count() !== (int) $volume->totalparts || $parts->sum('size') > min(20971520, $this->budget - $this->used)
                || $parts->count() + $this->attempts > $this->limit) {
                continue;
            }
            $stream = function () use ($client, $parts) {
                foreach ($parts as $row) {
                    yield $this->fetch($client, $row);
                }
            };
            if ($this->parity->assemble($stream())) {
                $ok++;
            } else {
                $failed++;
            }
        }
        $line('PAR2-Volumes '.json_encode(['candidates' => count($volumes), 'assembled' => $ok,
            'failed' => $failed, 'skipped' => count($volumes) - $ok - $failed, 'body_calls' => $this->attempts,
            'charged_mib' => round($this->used / 1048576, 2)]));
    }
}
