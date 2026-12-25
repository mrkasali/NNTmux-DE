<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\CollectionFileCheckStatus;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\SkippedSegmentProbe;
use App\Services\YencService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class YencSkippedCommand extends Command
{
    protected $signature = 'nntmux:yenc-skipped {--anchors=24}';

    protected $description = 'Compare unindexed u4e neighbours without counters to pending yEnc segments, read only';

    public function handle(YencService $decoder): int
    {
        $limit = filter_var($this->option('anchors'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 100],
        ]);
        if (! $limit || ! config('nntmux.german_video_only')) {
            $this->error('Requires strict DE mode and 1 to 100 anchors.');

            return self::FAILURE;
        }
        $group = DB::table('usenet_groups')->where('name', 'alt.binaries.u4e')->where('active', 1)->first();
        if (! $group) {
            $this->error('u4e inactive.');

            return self::FAILURE;
        }
        $anchors = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->join('parts as p', 'p.binaries_id', '=', 'b.id')
            ->where('c.groups_id', $group->id)->where('c.filecheck', CollectionFileCheckStatus::PendingCompletion->value)
            ->where(fn ($q) => $q->whereNull('c.releases_id')->orWhere('c.releases_id', 0))
            ->where('b.currentparts', 1)->where('b.totalparts', '>', 1)
            ->whereBetween('p.number', [$group->first_record, $group->last_record])
            ->whereBetween('p.size', [1, 4194304])->orderBy('p.number')
            ->get(['p.number', 'p.messageid', 'p.partnumber', 'b.totalparts', 'c.id'])->keyBy('id')->values();
        $count = $anchors->count();
        $samples = min($count, $limit);
        $this->line("u4e Filter=strikt, nur Analyse. Auswahl=$count Stichprobe=$samples");
        if (! $samples) {
            return self::FAILURE;
        }
        $nntp = new class extends NNTPService
        {
            public function rawArticle(string $id): ?string
            {
                $body = $this->_getMessageByMessageID($id, true);

                return is_string($body) ? $body : null;
            }
        };
        $probe = new SkippedSegmentProbe($decoder);
        $counts = ['windows' => 0, 'without_counter' => 0, 'same_poster' => 0, 'candidate_bodies' => 0,
            'anchors_with_adjacent_match' => 0, 'adjacent_missing_slots' => 0, 'crc_verified_files' => 0];
        $add = static function (string $key, int $n = 1) use (&$counts): void {
            $counts[$key] = ($counts[$key] ?? 0) + $n;
        };
        if ($nntp->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
            $this->error('NNTP connection failed.');

            return self::FAILURE;
        }
        $bytes = 0;
        $used = [];
        try {
            $info = $nntp->selectGroup($group->name);
            if (! is_array($info) || ! isset($info['first'], $info['last'])) {
                $this->error('NNTP group unavailable.');

                return self::FAILURE;
            }
            for ($i = 0; $i < $samples; $i++) {
                // Spread windows over the article range instead of sampling one recent upload.
                $a = $anchors[(int) floor(($i + 0.5) * $count / $samples)];
                $number = (int) $a->number;
                $lo = max((int) $info['first'], (int) $group->first_record, $number - 64);
                $hi = min((int) $info['last'], (int) $group->last_record, $number + 64);
                if ($lo > $number || $number > $hi) {
                    $add('outside_provider');
                    continue;
                }
                $rows = $nntp->getXOVER("$lo-$hi");
                if (! is_array($rows)) {
                    $add('overview_error');
                    continue;
                }
                $map = [];
                foreach ($rows as $h) {
                    $num = (int) ($h['Number'] ?? 0);
                    $id = trim((string) ($h['Message-ID'] ?? ''), '<> ');
                    if ($num >= $lo && $num <= $hi && preg_match('/\A[^<>\s\x00-\x1f]+@[^<>\s\x00-\x1f]+\z/', $id)) {
                        $map[$num] = [$id, $h];
                    }
                }
                if (! isset($map[$number]) || $map[$number][0] !== trim($a->messageid, '<> ')
                    || trim($map[$number][1]['From'] ?? '') === '') {
                    $add('anchor_mismatch');
                    continue;
                }
                $add('windows');
                if ((int) $a->totalparts > 13) {
                    $add('too_large_for_complete_sample');
                }
                [$anchorId, $header] = $map[$number];
                // Only consider neighbours not present in the local article range.
                $stored = DB::table('parts')->whereBetween('number', [$lo, $hi])->pluck('messageid')
                    ->mapWithKeys(static fn ($id) => [trim($id, '<> ') => true])->all();
                $possible = [];
                foreach ($map as $num => [$id, $h]) {
                    if ($num === $number || $id === $anchorId || isset($stored[$id]) || isset($used[$id])
                        || ! SkippedSegmentProbe::noCounter($h['Subject'] ?? '')) {
                        continue;
                    }
                    $add('without_counter');
                    if (($h['From'] ?? '') !== $header['From']) {
                        continue;
                    }
                    $add('same_poster');
                    $size = (int) ($h['Bytes'] ?? $h[':bytes'] ?? 0);
                    if ($size > 0 && $size <= 4194304) {
                        $possible[$id] = abs($num - $number);
                    }
                }
                if (! $possible) {
                    $add('no_candidates');
                    continue;
                }
                asort($possible, SORT_NUMERIC);
                $anchor = $nntp->rawArticle($anchorId);
                if ($anchor === null) {
                    $add('anchor_unavailable');
                    continue;
                }
                $bytes += strlen($anchor);
                $bodies = [];
                foreach (array_slice(array_keys($possible), 0, 12) as $id) {
                    $used[$id] = true;
                    $raw = $nntp->rawArticle($id);
                    if ($raw === null) {
                        $add('body_unavailable');
                        continue;
                    }
                    $bytes += strlen($raw);
                    $bodies[$id] = $raw;
                }
                $add('candidate_bodies', count($bodies));
                if (! $bodies) {
                    $add('no_readable_candidates');
                    continue;
                }
                foreach ($probe->compare($anchor, (int) $a->partnumber, (int) $a->totalparts, $bodies) as $key => $n) {
                    $add($key, $n);
                }
                unset($bodies, $anchor, $raw);
                $this->line('Fenster '.($i + 1)."/$samples, Kandidaten ".$counts['candidate_bodies']);
            }
        } finally {
            $nntp->doQuit();
        }
        $this->line('u4e '.json_encode($counts + ['MiB' => round($bytes / 1048576)]));
        $this->line('Keine Daten geaendert. Treffer gelten nur fuer die untersuchten Dateipositionen.');

        if (empty($counts['anchors_checked'])) {
            $this->warn('Kein eindeutiger Vergleich moeglich. Keine Aussage ueber fehlende Segmente.');
        }

        return $counts['windows'] > 0 ? self::SUCCESS : self::FAILURE;
    }
}
