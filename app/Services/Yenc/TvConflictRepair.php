<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\Binaries\{CrossPostOwnership, HeaderParser, HeaderStorageService, PartHandler};
use App\Services\Binaries\BinaryHandler;
use App\Services\CollectionsCleaningService;
use App\Support\SubjectFileCounter;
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

    /** Recheck a journal source by primary key, including normalized cross-post membership.
     * A shared collection is insufficient without matching collection and binary hashes. */
    public static function sourceStatus(int $gid, array $record, ?object $file, string $subject,
        string $collectionHash, string $binaryHash, bool $member): string
    {
        if (!$file || (int) $file->id !== $record[0]) {
            return 'h_source_gone';
        }
        if ((int) $file->groups_id !== $gid && !$member) {
            return 'h_wrong_group';
        }
        if ($file->collectionhash !== $collectionHash) {
            return 'h_collection';
        }
        if ($file->binaryhash !== $binaryHash) {
            return 'h_identity';
        }
        return match (TvConflicts::compare($record, $file, $subject)) {
            'same_file_number_different_subject', 'same_subject_different_total' => 'ok',
            'database_changed' => 'h_db_total',
            'overview_changed' => 'h_counter',
            default => 'h_subject',
        };
    }

    public function run(array $group, array $records, array $overview, bool $apply): array
    {
        $this->results = [];
        $id = (int) $group['id'];
        $name = $group['name'];
        if (!config('nntmux.german_video_only') || !in_array($name, ConflictJournal::GROUPS, true) || !$id) {
            throw new \LogicException('Unexpected group or filter');
        }
        $owner = new CrossPostOwnership;
        $parser = new HeaderParser;
        $headers = $conflicts = $keys = [];
        $stats = ['requested'=>count($records), 'verified'=>0, 'already_present'=>0, 'written'=>0];
        $files = DB::table('binaries as b')->join('collections as c', 'c.id', '=', 'b.collections_id')
            ->whereIn('b.id', array_unique(array_column($records, 0)))
            ->get(['b.id','b.name','b.totalparts','b.filenumber','b.binaryhash','b.collections_id',
                'c.groups_id','c.collectionhash'])->keyBy('id');
        $shared = [];
        foreach ($files as $file) {
            if ((int) $file->groups_id !== $id) {
                $shared[$file->collections_id] = true;
            }
        }
        $members = $shared ? array_fill_keys(DB::table('collection_groups')->whereIn('collections_id', array_keys($shared))
            ->where('group_name', $name)->pluck('collections_id')->all(), true) : [];
        $cleaner = new CollectionsCleaningService;
        $clean = [];
        foreach ($overview as $row) {
            if (isset($records[$row['Number']])) {
                $this->results[$row['Number']] = 'h_filtered';
            }
        }
        foreach ($parser->parse($overview, $name)['headers'] as $header) {
            $n = (int) $header['Number'];
            $record = $records[$n] ?? null;
            if (!$record) {
                continue;
            }
            if (PartHandler::validationError($header) !== null
                || !preg_match('/\A(?:<[^<>\s@]+@[^<>\s@]+>|[^<>\s@]+@[^<>\s@]+)\z/', trim($header['Message-ID']))) {
                $this->results[$n] = 'h_invalid';
                continue;
            }
            if (!$owner->isOwnedBy($header, $name)) {
                $this->results[$n] = 'h_crosspost';
                continue;
            }
            $subject = $header['matches'][1];
            $counter = SubjectFileCounter::parse($subject);
            $base = $clean[$subject] ??= $cleaner->collectionsCleaner($subject, $name)['name'];
            $file = $files[$record[0]] ?? null;
            $reason = self::sourceStatus($id, $record, $file, $header['Subject'],
                sha1($base.($counter['totalfiles'] ?? 0), true),
                hex2bin(BinaryHandler::identityHash($header, (int) ($counter['filenumber'] ?? 0))),
                $file && isset($members[$file->collections_id]));
            if ($reason !== 'ok') {
                $this->results[$n] = $reason;
                continue;
            }
            unset($this->results[$n]);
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
        $existingSlots = self::slots($id, $usable, $headers);
        $pending = [];
        foreach ($usable as $n => $key) {
            $header = $headers[$n];
            $existing = $existingSlots[$n] ?? null;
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
            $confirmed = self::slots($id, array_intersect_key($usable, $pending), $pending);
            foreach ($pending as $n => $header) {
                if (($confirmed[$n] ?? false) === true) {
                    $this->results[$n] = 'written';
                    $stats['written']++;
                }
            }
        }
        $stats['unconfirmed'] = count($records) - $stats['already_present'] - $stats['written'];
        return $stats;
    }

    /** Missing slots remain absent. Any duplicate row or identity mismatch blocks the slot. */
    public static function matchSlots(array $wanted, array $headers, iterable $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            $n = $wanted[$row->collectionhash][(int) $row->partnumber] ?? null;
            if ($n === null) {
                continue;
            }
            $header = $headers[$n];
            $found[$n] = !isset($found[$n]) && (int) $row->number === (int) $header['Number']
                && (int) $row->totalparts === (int) $header['matches'][3]
                && $row->messageid === trim($header['Message-ID']);
        }
        return $found;
    }

    private static function slots(int $group, array $keys, array $headers): array
    {
        $wanted = $numbers = [];
        foreach ($keys as $n => $key) {
            $slot = (int) $headers[$n]['matches'][2];
            $wanted[sha1("\0yenc:".$key, true)][$slot] = $n;
            $numbers[$slot] = true;
        }
        $rows = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
            ->join('parts as p', 'p.binaries_id', '=', 'b.id')
            ->where('c.groups_id', $group)->whereIn('c.collectionhash', array_keys($wanted))
            ->whereIn('p.partnumber', array_keys($numbers))
            ->get(['c.collectionhash','p.partnumber','p.number','p.messageid','b.totalparts']);
        return self::matchSlots($wanted, $headers, $rows);
    }
}
