<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Enums\CollectionFileCheckStatus;
use App\Support\SubjectFileCounter;
use Illuminate\Support\Facades\DB;

/**
 * Coverage of one collection. A file counter describes whole files, while the
 * yEnc suffix describes segments within one file. Neither can replace the other.
 */
final class CollectionCompletion
{
    public private(set) int $expected = 0;

    public private(set) int $received = 0;

    private int $files = 0;

    private bool $invalid = false;

    /** @var array<int, true> */
    private array $numbered = [];

    /** @var array<string, array<int, true>> */
    private array $volumes = [];

    public function add(string $name, int $number, int $expected, int $received): void
    {
        if ($expected < 1 || $received < 1 || $received > $expected) {
            $this->invalid = true;
        }
        $this->expected += $expected;
        $this->received += $received;

        if ($number === 0 && preg_match('~\.nzb(?:\.gz)?(?=["\s]|$)~i', $name)
            && (SubjectFileCounter::parse($name)['filenumber'] ?? null) === 0) {
            return;
        }

        $this->files++;
        if ($number > 0) {
            $this->numbered[$number] = true;
        }

        // Keep independent archives separate and ignore parity files such as .rar.par2.
        if (preg_match('~(?:^|")([^"]*?)\.(part|r|7z\.|zip\.)(\d+)(\.rar)?(?="|\s+yEnc\b|$)~i', $name, $match)) {
            $type = strtolower($match[2]);
            if (($type === 'part') !== isset($match[4]) || ($type === 'r' && strlen($match[3]) < 2)) {
                return;
            }
            $stem = str_contains($name, '"') ? $match[1] : SubjectFileCounter::strip($match[1]);
            $this->volumes[strtolower(trim($stem)).'.'.$type][(int) $match[3]] = true;
        }
    }

    public function eligible(int $declaredFiles, int $threshold, string $subject = ''): bool
    {
        return $this->holdReason($declaredFiles, $threshold, $subject) === null;
    }

    public function holdReason(int $declaredFiles, int $threshold, string $subject = ''): ?string
    {
        // Split sets have no parity data to recover missing segments.
        if ($threshold < 100 && str_contains($subject, '__NZBSPLIT__') && config('nntmux.nzbsplit_require_complete_sets', true)) {
            $threshold = 100;
        }
        if ($this->invalid) {
            return 'invalid_parts';
        }
        if ($this->files === 0) {
            return 'no_files';
        }
        if ($this->received * 100 < $threshold * $this->expected) {
            return 'missing_parts';
        }
        if ($this->files < $declaredFiles) {
            return 'missing_files';
        }
        if ($this->numbered !== []) {
            for ($file = 1; $file <= $declaredFiles; $file++) {
                if (! isset($this->numbered[$file])) {
                    return 'file_gap';
                }
            }
        }

        foreach ($this->volumes as $volumes) {
            $numbers = array_keys($volumes);
            if (max($numbers) - min($numbers) + 1 > count($numbers)) {
                return 'volume_gap';
            }
        }

        return null;
    }

    /**
     * Validate only candidates promoted in this transaction. Held rows leave
     * the reconciliation queue until a header chunk adds more parts.
     *
     * @param  list<int>  $ids
     */
    public static function holdIncomplete(array $ids, CollectionFileCheckStatus $status, int $threshold): void
    {
        $strict = (bool) config('nntmux.german_video_only');
        if ($strict) {
            $threshold = 100;
        }
        $rows = DB::table('collections as c')
            ->leftJoin('binaries as b', 'b.collections_id', '=', 'c.id')
            ->whereIn('c.id', $ids)->where('c.filecheck', $status->value)
            ->select(['c.id', 'c.groups_id', 'c.totalfiles', 'b.name', 'b.filenumber', 'b.totalparts', 'b.currentparts'])
            ->when($threshold < 100, static fn ($query) => $query->addSelect('c.subject'))
            ->orderBy('c.id')->cursor();

        $held = [];
        $metrics = $strict ? new \App\Support\VideoFilterStats : null;
        $group = 0;
        $previous = null;
        $declared = 0;
        $subject = '';
        $coverage = new self;
        foreach ($rows as $row) {
            if ($previous !== (int) $row->id) {
                if ($previous !== null && ($reason = $coverage->holdReason($declared, $threshold, $subject)) !== null) {
                    $held[] = $previous;
                    $metrics?->count('Vollständigkeit', $group, $reason);
                }
                $previous = (int) $row->id;
                $declared = (int) $row->totalfiles;
                $group = (int) $row->groups_id;
                $subject = (string) ($row->subject ?? '');
                $coverage = new self;
            }
            $coverage->add((string) $row->name, (int) $row->filenumber, (int) $row->totalparts, (int) $row->currentparts);
        }
        if ($previous !== null && ($reason = $coverage->holdReason($declared, $threshold, $subject)) !== null) {
            $held[] = $previous;
            $metrics?->count('Vollständigkeit', $group, $reason);
        }
        if ($held !== []) {
            $affected = DB::table('collections')->whereIn('id', $held)->where('filecheck', $status->value)
                ->update(['filecheck' => CollectionFileCheckStatus::PendingCompletion->value]);
            if ($affected === count($held)) {
                $metrics?->flush();
            } elseif ($affected > 0 && $strict) {
                \App\Support\VideoFilterStats::event('Vollständigkeit', 0, 'held', $affected);
            }
        }
    }
}
