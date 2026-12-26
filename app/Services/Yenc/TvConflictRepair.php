<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\{CrossPostOwnership, HeaderParser, HeaderStorageService, PartHandler};
use Illuminate\Support\Facades\DB;

/** Recheck cached collisions. A verified alternate file gets its own collection.
 * The old binary, its parts and the normal scan pointers are never edited here. */
final class TvConflictRepair
{
    public array $results = [];

    /** Refuse all contenders for a duplicated slot or Message-ID. */
    public static function unique(array $headers, array $keys): array
    {
        $slots = $messages = $candidates = [];
        foreach ($keys as $n => $key) {
            if (!isset($headers[$n]) || !preg_match('/\A[a-f0-9]{64}\z/', $key)) {
                continue;
            }
            $row = $headers[$n];
            $mid = trim($row['Message-ID'], '<> ');
            $slot = $key.':'.(int) $row['matches'][2];
            $slots[$slot] = ($slots[$slot] ?? 0) + 1;
            $messages[$mid] = ($messages[$mid] ?? 0) + 1;
            $candidates[$n] = [$slot, $mid];
        }
        $result = [];
        foreach ($candidates as $n => [$slot, $mid]) {
            if ($slots[$slot] === 1 && $messages[$mid] === 1) {
                $result[$n] = $keys[$n];
            }
        }
        return $result;
    }

    public function run(array $group, array $records, array $overview, bool $apply): array
    {
        $this->results = [];
        $id = (int) $group['id'];
        $name = $group['name'];
        if (!config('nntmux.german_video_only') || $name !== 'alt.binaries.tv.deutsch' || !$id) {
            throw new \LogicException('Unexpected group or filter');
        }
        $owner = new CrossPostOwnership;
        $parser = new HeaderParser;
        $headers = $conflicts = $keys = [];
        $stats = ['requested'=>count($records), 'verified'=>0, 'already_present'=>0, 'written'=>0];
        $files = DB::table('binaries as b')->join('collections as c', 'c.id', '=', 'b.collections_id')
            ->whereIn('b.id', array_unique(array_column($records, 0)))->where('c.groups_id', $id)
            ->get(['b.id','b.name','b.totalparts','b.filenumber'])->keyBy('id');
        foreach ($parser->parse($overview, $name)['headers'] as $header) {
            $n = (int) $header['Number'];
            $record = $records[$n] ?? null;
            if (!$record || PartHandler::validationError($header) !== null || !$owner->isOwnedBy($header, $name)
                || !preg_match('/\A(?:<[^<>\s@]+@[^<>\s@]+>|[^<>\s@]+@[^<>\s@]+)\z/', trim($header['Message-ID']))
                || TvConflicts::compare($record, $files[$record[0]] ?? null, $header['Subject']) !== 'same_file_number_different_subject') {
                continue;
            }
            $conflicts[$n] = [$n, ...$record];
            $headers[$n] = $header;
        }
        $stats['not_eligible'] = count($records) - count($headers);
        $server = config('nntmux_nntp.use_alternate_nntp_server') ? 'alternate' : 'main';
        $batch = new RepairBatch((int) config("nntmux_nntp.{$server}_nntp_connections"), $id, true);
        try {
            foreach ($batch->check($headers, $conflicts) as $n => $result) {
                if (preg_match('/\A[a-f0-9]{64}\z/', $result)) {
                    $keys[$n] = $result;
                } else {
                    $this->results[$n] = $result;
                    $stats[$result] = ($stats[$result] ?? 0) + 1;
                }
            }
        } finally {
            $batch->close();
        }
        $stats['budget'] = $batch->metrics();
        $stats['diagnostics'] = $batch->diagnostics;
        $usable = self::unique($headers, $keys);
        foreach (array_diff_key($keys, $usable) as $n => $_) {
            $this->results[$n] = 'ambiguous';
        }
        $stats['ambiguous'] = count($keys) - count($usable);
        $stats['verified'] = count($usable);
        $stats['verified_files'] = count(array_unique($usable));
        if ($apply) {
            $stats['unconfirmed'] = count($records);
        }
        if (!$apply || !$usable) {
            return $stats;
        }
        $storage = new HeaderStorageService;
        $pending = [];
        foreach ($usable as $n => $key) {
            $header = $headers[$n];
            $existing = self::slot($id, $key, $header);
            if ($existing !== null) {
                $label = $existing ? 'already_present' : 'occupied';
                $this->results[$n] = $label;
                $stats[$label] = ($stats[$label] ?? 0) + 1;
                continue;
            }
            $header['_verifiedYencKey'] = $key;
            $this->results[$n] = 'storage_failed';
            $pending[$n] = $header;
        }
        if ($pending) {
            $storage->store(array_values($pending), $group, false);
            foreach ($pending as $n => $header) {
                if (self::slot($id, $usable[$n], $header) === true) {
                    $this->results[$n] = 'written';
                    $stats['written']++;
                }
            }
        }
        $stats['unconfirmed'] = count($records) - $stats['already_present'] - $stats['written'];
        return $stats;
    }

    private static function slot(int $group, string $key, array $header): ?bool
    {
        $row = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->join('parts as p', 'p.binaries_id', '=', 'b.id')
            ->where('c.groups_id', $group)->where('c.collectionhash', sha1("\0yenc:".$key, true))
            ->where('p.partnumber', (int) $header['matches'][2])
            ->first(['p.number','p.messageid','b.totalparts']);
        return !$row ? null : ((int) $row->number === (int) $header['Number']
            && (int) $row->totalparts === (int) $header['matches'][3]
            && $row->messageid === trim($header['Message-ID']));
    }
}
