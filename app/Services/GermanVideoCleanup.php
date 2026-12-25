<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Release;
use App\Models\UsenetGroup;
use App\Services\Nzb\NzbService;
use App\Services\Releases\ReleaseManagementService;
use App\Services\Search\Support\ReleaseIndexProjection;
use App\Support\GermanVideo;
use RuntimeException;

final class GermanVideoCleanup
{
    public function __construct(private NzbService $nzb, private ReleaseManagementService $management) {}

    /** @return array<string,int> */
    public function run(bool $apply): array
    {
        if (! config('nntmux.german_video_only') || ($apply && ! config('nntmux.purge_non_german_video'))) {
            throw new RuntimeException('German video policy or purge permission missing.');
        }
        $stats = ['keep' => 0, 'reject' => 0, 'deleted' => 0, 'nzbs' => 0, 'groups' => 0];
        $groups = UsenetGroup::query()->where('active', 1)->orWhere('backfill', 1)->pluck('name', 'id');
        foreach ($groups as $id => $group) {
            if (GermanVideo::excludedGroup($group) && $apply) {
                $stats['groups'] += UsenetGroup::query()->whereKey($id)
                    ->where(fn ($q) => $q->where('active', 1)->orWhere('backfill', 1))
                    ->update(['active' => 0, 'backfill' => 0]);
            }
        }

        foreach (ReleaseIndexProjection::query()->lazyById(250, 'r.id', 'id') as $row) {
            $reason = GermanVideo::documentDecision((array) $row);
            if ($reason === 'accepted') {
                $stats['keep']++;

                continue;
            }
            $stats['reject']++;
            if (! $apply) {
                continue;
            }
            $guid = (string) $row->guid;
            if (! preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $guid)) {
                throw new RuntimeException('Unexpected GUID for release '.$row->id);
            }
            if ($this->nzb->nzbPath($guid) !== false) {
                if (! $this->nzb->deleteNzb($guid)) {
                    throw new RuntimeException('NZB removal failed for '.$row->id);
                }
                $stats['nzbs']++;
            }
            $this->management->deleteMultiple([$guid]);
            clearstatcache();
            if (Release::query()->whereKey($row->id)->exists() || $this->nzb->nzbPath($guid) !== false) {
                throw new RuntimeException('Removal incomplete for '.$row->id);
            }
            $stats['deleted']++;
            \App\Support\VideoFilterStats::event('Nachkontrolle', (int) ($row->groups_id ?? 0), $reason);
        }

        return $stats;
    }
}
