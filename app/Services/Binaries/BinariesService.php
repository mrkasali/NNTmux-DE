<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Models\UsenetGroup;
use App\Services\Configuration\ProcessingRuntimeStateRepository;
use App\Services\NNTP\NNTPService;
use App\Services\Yenc\RepairBatch;
use App\Support\VideoFilterStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Service for downloading and processing of Usenet binary headers.
 *
 * This service orchestrates the header processing workflow using:
 * - HeaderParser for parsing and filtering headers
 * - HeaderStorageService for storing headers to database
 * - MissedPartHandler for part repair tracking
 * - BinariesConfig for configuration
 */
class BinariesService
{
    private BinariesConfig $config;

    private HeaderParser $headerParser;

    private HeaderStorageService $headerStorage;

    private MissedPartHandler $missedPartHandler;

    private ?NNTPService $nntp = null;

    private ?RepairBatch $repairBatch = null;
    private array $deferred = [];

    private ProcessingRuntimeStateRepository $runtimeState;

    // Timing metrics
    private float $timeHeaders = 0;

    private float $timeCleaning = 0;

    private float $timeInsert = 0;

    private Carbon $startLoop;

    private Carbon $startCleaning;

    private Carbon $startPR;

    private Carbon $startUpdate;

    // Scan state
    /**
     * @var array<string, mixed>
     */
    private array $groupMySQL = [];

    private int $first = 0;

    private int $last = 0;

    private int $notYEnc = 0;

    private int $headersBlackListed = 0;

    /** Cross-posted headers skipped because another group's worker stores them. */
    private int $headersCrossPosted = 0;

    /** @var array<int, true> */
    private array $headersReceived = [];

    /** @var array<string, int|null> group name => usenet_groups.id, for postdate() */
    private array $groupIdsByName = [];

    public function __construct(
        ?BinariesConfig $config = null,
        ?HeaderParser $headerParser = null,
        ?HeaderStorageService $headerStorage = null,
        ?MissedPartHandler $missedPartHandler = null,
        ?NNTPService $nntp = null,
        ?ProcessingRuntimeStateRepository $runtimeState = null,
        private readonly ?CrossPostOwnership $crossPostOwnership = null,
    ) {
        $this->config = $config ?? BinariesConfig::fromSettings();
        $this->headerParser = $headerParser ?? new HeaderParser;
        $this->headerStorage = $headerStorage ?? new HeaderStorageService(config: $this->config);
        $this->missedPartHandler = $missedPartHandler ?? new MissedPartHandler(
            $this->config->partRepairLimit,
            $this->config->partRepairMaxTries,
            $this->config->sqlChunkSize
        );
        $this->nntp = $nntp;
        $this->runtimeState = $runtimeState ?? app(ProcessingRuntimeStateRepository::class);
        $this->startUpdate = Carbon::now();
    }

    /**
     * Set NNTP connection (for external injection).
     */
    public function setNntp(NNTPService $nntp): void
    {
        $this->nntp = $nntp;
    }

    /**
     * Get the NNTP connection, creating one if needed.
     */
    public function getNntp(): NNTPService
    {
        if ($this->nntp === null) {
            $this->nntp = new NNTPService;
        }

        return $this->nntp;
    }

    /**
     * Get the configuration object.
     */
    public function getConfig(): BinariesConfig
    {
        return $this->config;
    }

    /**
     * Get the message buffer size.
     */
    public function getMessageBuffer(): int
    {
        return $this->config->messageBuffer;
    }

    /**
     * Download new headers for all active groups.
     *
     * @param  int  $maxHeaders  (Optional) How many headers to download max.
     *
     * @throws \Exception
     * @throws \Throwable
     */
    public function updateAllGroups(int $maxHeaders = 100000): void
    {
        $groups = UsenetGroup::getActive()->toArray();
        $groupCount = \count($groups);

        if ($groupCount === 0) {
            $this->log(
                'No groups specified. Ensure groups are added to NNTmux\'s database for updating.',
                __FUNCTION__,
                'warning'
            );

            return;
        }

        $counter = 1;
        $allTime = now();

        $this->log(
            'Updating: '.$groupCount.' group(s) - Using compression? '.($this->config->compressedHeaders ? 'Yes' : 'No'),
            __FUNCTION__,
            'header'
        );

        foreach ($groups as $group) {
            $this->log(
                'Starting group '.$counter.' of '.$groupCount,
                __FUNCTION__,
                'header'
            );

            try {
                $this->updateGroup($group, $maxHeaders);
            } catch (\Throwable $e) {
                $this->logError('Error updating group '.$group['name'].': '.$e->getMessage());
            }

            $counter++;
        }

        $endTime = now()->diffInSeconds($allTime, true);
        $this->log(
            'Updating completed in '.$endTime.Str::plural(' second', (int) $endTime),
            __FUNCTION__,
            'primary'
        );
    }

    /**
     * Log the indexer start time.
     */
    public function logIndexerStart(): void
    {
        $this->runtimeState->markBinaryRun();
    }

    /**
     * Download new headers for a single group.
     *
     * @param  array<string, mixed>  $groupMySQL  Array of MySQL results for a single group.
     * @param  int  $maxHeaders  (Optional) How many headers to download max.
     *
     * @throws \Exception
     * @throws \Throwable
     */
    public function updateGroup(array $groupMySQL, int $maxHeaders = 0): void
    {
        $startGroup = now();
        $this->logIndexerStart();

        $nntp = $this->getNntp();

        // Select the group on the NNTP server
        $groupNNTP = $this->selectNntpGroup($groupMySQL, $nntp);
        if ($groupNNTP === null) {
            return;
        }

        if ($this->config->echoCli) {
            cli()->primary('Processing '.$groupMySQL['name']);
        }

        // New headers must not wait behind the previous repair backlog.
        $repairAfter = WantedQueue::enabled() && (int) $groupMySQL['last_record'] !== 0 && $this->config->partRepair;
        // Keep the existing order when the feature is disabled.
        if (!$repairAfter && (int) $groupMySQL['last_record'] !== 0 && $this->config->partRepair) {
            if ($this->config->echoCli) {
                cli()->primary('Part repair enabled. Checking for missing parts.');
            }
            $this->partRepair($groupMySQL);
        } elseif (!$repairAfter && $this->config->echoCli && (int) $groupMySQL['last_record'] !== 0) {
            cli()->primary('Part repair disabled by user.');
        }

        // Generate postdate for first record, for those that upgraded
        if ($groupMySQL['first_record_postdate'] === null && (int) $groupMySQL['first_record'] !== 0) {
            $groupMySQL['first_record_postdate'] = $this->postdate($groupMySQL['first_record'], $groupNNTP);
            UsenetGroup::query()->where('id', $groupMySQL['id'])->update([
                'first_record_postdate' => Carbon::createFromTimestamp($groupMySQL['first_record_postdate'], date_default_timezone_get()),
            ]);
        }

        // Calculate article range
        $range = $this->calculateArticleRange($groupMySQL, $groupNNTP, $maxHeaders);

        if ($range['total'] <= 0) {
            $this->outputNoNewArticles($groupMySQL, $groupNNTP, $range);
            if ($repairAfter) {
                $this->partRepair($groupMySQL);
            }

            return;
        }

        $this->outputNewArticlesInfo($groupMySQL, $groupNNTP, $range);
        $this->processArticleRange($groupMySQL, $groupNNTP, $range);
        if ($repairAfter) {
            $this->partRepair($groupMySQL);
        }

        if ($this->config->echoCli) {
            $endGroup = now()->diffInSeconds($startGroup, true);
            cli()->primary(
                PHP_EOL.'Group '.$groupMySQL['name'].' processed in '.$endGroup.Str::plural(' second', (int) $endGroup)
            );
        }
    }

    /**
     * Loop over range of wanted headers, insert headers into DB.
     *
     * @param  array<string, mixed>  $groupMySQL  The group info from mysql.
     * @param  int  $first  The oldest wanted header.
     * @param  int  $last  The newest wanted header.
     * @param  string  $type  Is this part repair or update or backfill?
     * @param  array<int, mixed>|null  $missingParts  If we are running in part repair, the list of missing article numbers.
     * @return array<string, mixed> Empty on failure.
     *
     * @throws \Exception
     * @throws \Throwable
     */
    public function scan(array $groupMySQL, int $first, int $last, string $type = 'update', ?array $missingParts = null): array
    {
        $this->startLoop = Carbon::now();
        $this->groupMySQL = $groupMySQL;
        $this->last = $last;
        $this->first = $first;
        $this->notYEnc = $this->headersBlackListed = $this->headersCrossPosted = 0;
        $this->headersReceived = [];

        $returnArray = [];
        $partRepair = ($type === 'partrepair');
        // Fresh per scan, so first_record changes from backfill are picked up.
        // Part repair fetches this group's own missing articles and is never filtered.
        $ownership = $partRepair ? null : ($this->crossPostOwnership ?? new CrossPostOwnership);
        $addToPartRepair = ($type === 'update' && $this->config->partRepair);

        // Download headers from NNTP
        $track = ! $partRepair && config('nntmux.german_video_only');
        $groupId = (int) $groupMySQL['id'];
        $headers = $this->downloadHeaders($partRepair);
        if ($headers === null) {
            // partRepair accounts for each selected number once, including failed requests.
            if (! $partRepair) {
                if ($track) {
                    VideoFilterStats::event('Abruf', $groupId, 'overview_error');
                }
                // An unavailable range is not a successful empty overview.
                throw new \RuntimeException("NNTP overview failed for group $groupId ($first-$last)");
            }

            return $returnArray;
        }

        $this->startCleaning = Carbon::now();
        $this->timeHeaders = $this->startCleaning->diffInSeconds($this->startLoop, true);

        $msgCount = \count($headers);
        if ($msgCount < 1) {
            if ($track) {
                VideoFilterStats::event('Abruf', $groupId, 'overview_empty');
            }
            return $returnArray;
        }

        // Extract article range info
        $returnArray = $this->headerParser->getArticleRange($headers, (int) $this->first, (int) $this->last);

        if (! $partRepair && $returnArray === []) {
            if ($track) {
                VideoFilterStats::event('Abruf', $groupId, 'overview_invalid');
            }
            throw new \RuntimeException("No valid article numbers for group $groupId ($first-$last)");
        }

        // Parse and store one bounded chunk at a time. The previous flow built
        // a second full-size parsed header array before storage, doubling peak
        // memory for large XOVER responses.
        $this->startUpdate = Carbon::now();  // Reset before storage begins
        $this->timeCleaning = $this->startUpdate->diffInSeconds($this->startCleaning, true);

        $headersNotInserted = [];
        $failureCounts = [];
        $conflicts = [];
        $repairedNumbers = [];
        $missingPartSet = $missingParts === null
            ? null
            : array_fill_keys(array_map('intval', $missingParts), true);
        $validHeaders = 0;
        $totalHeaders = \count($headers);
        for ($offset = 0; $offset < $totalHeaders; $offset += $this->config->headerChunkSize) {
            $rawChunk = array_slice($headers, $offset, $this->config->headerChunkSize);
            if (! $partRepair) {
                $rawChunk = array_values(array_filter($rawChunk, static fn ($row): bool =>
                    isset($row['Number']) && is_numeric($row['Number'])
                    && $row['Number'] >= $first && $row['Number'] <= $last
                ));
            }
            $validHeaders += count($rawChunk);
            $this->headerParser->reset();
            $parseResult = $this->headerParser->parse($rawChunk, $groupMySQL['name'], $partRepair, $missingPartSet);

            foreach ($parseResult['received'] ?? [] as $number) {
                $this->headersReceived[(int) $number] = true;
            }
            foreach ($parseResult['repaired'] ?? [] as $number) {
                $repairedNumbers[(int) $number] = true;
            }
            $this->notYEnc += (int) $parseResult['notYEnc'];
            $this->headersBlackListed += (int) $parseResult['blacklisted'];
            $this->headerParser->flushBlacklistUpdates();

            if ($ownership !== null) {
                $owned = array_values(array_filter(
                    $parseResult['headers'],
                    static fn (array $header): bool => $ownership->isOwnedBy($header, (string) $groupMySQL['name'])
                ));
                $this->headersCrossPosted += \count($parseResult['headers']) - \count($owned);
                $parseResult['headers'] = $owned;
            }

            if ($parseResult['headers'] !== []) {
                try {
                    foreach ($this->headerStorage->store($parseResult['headers'], $groupMySQL, $addToPartRepair) as $failed) {
                        $headersNotInserted[] = $failed;
                        if (($track || $partRepair) && ($conflict = $this->headerStorage->totalConflict($failed)) !== null) {
                            $conflicts[$failed] = $conflict;
                        }
                        if ($track) {
                            $reason = $this->headerStorage->failureReason($failed);
                            $failureCounts[$reason] = ($failureCounts[$reason] ?? 0) + 1;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error('Binary header storage failed', [
                        'groups_id' => $groupMySQL['id'],
                        'article_count' => \count($parseResult['headers']),
                        'exception' => $e::class,
                        'code' => $e->getCode(),
                    ]);
                    foreach ($parseResult['headers'] as $failedHeader) {
                        if (isset($failedHeader['Number'])) {
                            $headersNotInserted[] = $failedHeader['Number'];
                            $failureCounts['Storage exception'] = ($failureCounts['Storage exception'] ?? 0) + 1;
                        }
                    }
                }
            }

            // Probe only selected repair articles, after the storage transaction
            // and its advisory lock have both ended. Never trust an XOVER field.
            if ($partRepair && $conflicts && $this->repairBatch !== null) {
                $candidates = [];
                foreach ($parseResult['headers'] as $candidate) {
                    $number = (int) $candidate['Number'];
                    if (!isset($conflicts[$number], $repairedNumbers[$number])) {
                        continue;
                    }
                    $candidates[$number] = $candidate;
                }
                foreach ($this->repairBatch->check($candidates, $conflicts) as $number => $result) {
                    if (preg_match('/\A[a-f0-9]{64}\z/', $result)) {
                        $result = $this->isolateConflict($candidates[$number], $groupMySQL, $result);
                    }
                    if ($result === 'Prueflimit') {
                        $this->deferred[$number] = true;
                    }
                    VideoFilterStats::event('yEnc Zuordnung', $groupId, $result);
                    if ($result === 'Separat bestaetigt') {
                        $headersNotInserted = array_diff($headersNotInserted, [$number]);
                    }
                    // Only inconclusive results qualify for repeat detection.
                    // Deferred requests are also excluded from attempt charging.
                    if ($result !== 'Nicht eindeutig') {
                        unset($conflicts[$number]);
                    }
                }
            }
            unset($rawChunk, $parseResult);
        }
        unset($headers);

        if ($this->config->echoCli && ! $partRepair) {
            $this->outputHeaderInitial();
        }

        $this->startPR = Carbon::now();
        $this->timeInsert = $this->startPR->diffInSeconds($this->startUpdate, true);

        $repeated = [];
        if ($conflicts && config('nntmux.german_video_only')) {
            if (getenv('NNTMUX_DE_JOURNAL') === '1') {
                try {
                    \App\Services\Yenc\ConflictJournal::save($groupId, $conflicts, 'live');
                } catch (\Throwable $e) {
                    Log::warning('Conflict journal unavailable', ['group'=>$groupId, 'error'=>$e::class]);
                    VideoFilterStats::event('Journal', $groupId, 'save_failed');
                }
            }
            $repeated = \App\Services\Yenc\TotalConflict::remember($groupId, $conflicts, $partRepair);
        }
        // The parser also retires non-binary and blacklisted rows. They are
        // terminal skips, not recovered parts. Never count them as stored.
        if ($partRepair && $repairedNumbers !== []) {
            $retired = array_values(array_diff(array_keys($repairedNumbers), $headersNotInserted));
            // End only an identical, confirmed repeat. No part is attached or counted as recovered.
            $this->missedPartHandler->removeRepairedParts([...$retired, ...$repeated], $groupMySQL['id']);
            if (config('nntmux.german_video_only')) {
                $repairStats = new VideoFilterStats;
                $repairStats->count('Reparatur', $groupId, 'Wiederholter Segmentkonflikt', count($repeated));
                $skipped = $this->notYEnc + $this->headersBlackListed;
                $repairStats->count('Reparatur', $groupId, 'Gefiltert', $skipped);
                $repairStats->count('Reparatur', $groupId, 'Ohne Speicherfehler verarbeitet', count($retired) - $skipped);
                $held = array_intersect($headersNotInserted, array_keys($this->deferred));
                $repairStats->count('Reparatur', $groupId, 'Zurueckgestellt', count($held));
                $repairStats->count('Reparatur', $groupId, 'Speicherfehler', count($headersNotInserted) - count($held));
                $repairStats->flush();
            }
        }

        // Handle part repair tracking
        if ($addToPartRepair) {
            $this->handlePartRepairTracking($headersNotInserted);
        } elseif ($type === 'backfill' && $this->config->partRepair && $headersNotInserted !== []) {
            // Headers lost to a storage rollback during backfill get repaired too.
            $this->missedPartHandler->addMissingParts($headersNotInserted, $this->groupMySQL['id']);
        }

        if ($track) {
            $stats = new VideoFilterStats;
            $received = count($this->headersReceived);
            $stats->count('Zeit_ms', $groupId, 'NNTP', (int) round($this->timeHeaders * 1000));
            $stats->count('Zeit_ms', $groupId, 'Parser_DB', (int) round(($this->timeCleaning + $this->timeInsert) * 1000));
            $stats->count('Zeit_ms', $groupId, 'Reparatur', (int) round($this->startPR->diffInSeconds(Carbon::now(), true) * 1000));
            $stats->count('Durchsatz', $groupId, 'Header', $received);
            $stats->count('Durchsatz', $groupId, 'Bloecke');
            $stats->count('Artikelnummern', $groupId, 'received', $received);
            $stats->count('Artikelnummern', $groupId, 'not_returned', $last - $first + 1 - $received);
            $stats->count('Header', $groupId, 'outside', $msgCount - $validHeaders);
            $stats->count('Header', $groupId, 'not_yenc', $this->notYEnc);
            $stats->count('Header', $groupId, 'blacklisted', $this->headersBlackListed);
            $stats->count('Header', $groupId, 'crosspost', $this->headersCrossPosted);
            $stats->count('Header', $groupId, 'store_failed', count($headersNotInserted));
            foreach ($failureCounts as $reason => $count) {
                $stats->count('Headerfehler', $groupId, $reason, $count);
            }
            $stats->count('Header', $groupId, 'submitted', $validHeaders - $this->notYEnc
                - $this->headersBlackListed - $this->headersCrossPosted - count($headersNotInserted));
            $stats->flush();
        }

        $this->outputHeaderDuration();

        return $returnArray;
    }

    private function isolateConflict(array $header, array $group, string $key): string
    {
        try {
            $id = trim($header['Message-ID']);
            $header['_verifiedYencKey'] = $key;
            if ($this->headerStorage->store([$header], $group, false) !== []) {
                return 'Speicherfehler';
            }
            // INSERT IGNORE may have kept a different article at this slot.
            $actual = DB::table('collections as c')->join('binaries as b', 'b.collections_id', '=', 'c.id')
                ->join('parts as p', 'p.binaries_id', '=', 'b.id')
                ->where('c.collectionhash', sha1("\0yenc:".$key, true))->where('c.groups_id', $group['id'])
                ->where('b.totalparts', $header['matches'][3])->where('p.partnumber', $header['matches'][2])
                ->where('p.number', $header['Number'])->value('p.messageid');

            return $actual === $id ? 'Separat bestaetigt' : 'Slot nicht bestaetigt';
        } catch (\Throwable) {
            return 'Prueffehler';
        }
    }

    /**
     * Attempt to get missing article headers.
     *
     * @param  array<string, mixed>  $groupArr  The info for this group from mysql.
     *
     * @throws \Exception
     * @throws \Throwable
     */
    public function partRepair(array $groupArr): void
    {
        $this->deferred = [];
        $missingParts = $this->missedPartHandler->getMissingParts($groupArr['id']);
        $missingCount = \count($missingParts);

        if ($missingCount === 0) {
            $this->missedPartHandler->cleanupExhaustedParts($groupArr['id']);

            return;
        }

        if ($this->config->echoCli) {
            cli()->primary('Attempting to repair '.number_format($missingCount).' parts.');
        }

        // Group into continuous ranges
        $ranges = $this->groupMissingPartsIntoRanges($missingParts);

        // The multi-group journal owns all conflict BODY reads when enabled.
        if (getenv('NNTMUX_DE_JOURNAL') !== '1' && (int) $groupArr['id'] === 53
            && $groupArr['name'] === 'alt.binaries.hdtv.german' && config('nntmux.german_video_only')) {
            $server = config('nntmux_nntp.use_alternate_nntp_server') ? 'alternate' : 'main';
            $this->repairBatch = new RepairBatch((int) config("nntmux_nntp.{$server}_nntp_connections"), (int) $groupArr['id']);
        }
        try {
            foreach ($ranges as $range) {
                if ($this->config->echoCli) {
                    echo \chr(random_int(45, 46)).PHP_EOL;
                }
                $this->scan($groupArr, $range['partfrom'], $range['partto'], 'partrepair', $range['partlist']);
            }
        } finally {
            if ($this->repairBatch !== null) {
                $this->repairBatch->close();
                $metrics = new VideoFilterStats;
                foreach ($this->repairBatch->metrics() as $label => $value) {
                    $metrics->count('yEnc Pool', (int) $groupArr['id'], $label, $value);
                }
                $metrics->flush();
                $this->repairBatch = null;
            }
        }

        // Do not charge unrelated articles enqueued during a long NNTP fetch.
        $attempted = array_diff(array_column($missingParts, 'numberid'), array_keys($this->deferred));
        $remainingCount = count($this->deferred) + $this->missedPartHandler->chargeSelected((int) $groupArr['id'], $attempted);

        if ($this->config->echoCli) {
            cli()->primary(PHP_EOL.number_format($missingCount - $remainingCount).' repair requests retired (including filtered headers).');
        }

        // Remove articles that exceeded max tries
        $this->missedPartHandler->cleanupExhaustedParts($groupArr['id']);
    }

    /**
     * Returns unix time for an article number.
     *
     * @param  int|string  $post  The article number to get the time from.
     * @param  array<string, mixed>  $groupData  Usenet group info from NNTP selectGroup method.
     * @return int Timestamp.
     *
     * @throws \Exception
     */
    public function postdate(int|string $post, array $groupData): int
    {
        $nntp = $this->getNntp();
        $currentPost = (int) $post;
        $attempts = 0;
        $date = 0;

        $groupId = $this->resolvePostdateGroupId($groupData);

        do {
            // Try to get the article date locally first.
            //
            // This query joins parts -> binaries -> collections starting from
            // `parts.number = ?`. The parts table has PRIMARY KEY
            // (binaries_id, number), so without a separate index on `number`
            // the planner can only full-scan parts. The
            // `ix_parts_number` index added in the
            // 2026_05_05 add_cbp_query_indexes migration makes this an index
            // lookup; do not drop it without revisiting this call site.
            // LIMIT 1 is fine because we just need any matching collection
            // date for the article. Article numbers are only unique within
            // a group, so the collection must belong to the group asked about.
            $local = $groupId === null ? [] : DB::select(
                'SELECT c.date AS date FROM collections c
                    INNER JOIN binaries b ON(c.id=b.collections_id)
                    INNER JOIN parts p ON(b.id=p.binaries_id)
                    WHERE p.number = ? AND c.groups_id = ?
                    LIMIT 1',
                [$currentPost, $groupId]
            );

            if (! empty($local)) {
                $date = $local[0]->date;
                break;
            }

            // Try usenet
            $header = $nntp->getXOVER((string) $currentPost);
            if (! NNTPService::isError($header) && isset($header[0]['Date']) && $header[0]['Date'] !== '') {
                $date = $header[0]['Date'];
                break;
            }

            // Try a different article number
            $currentPost = $this->getNextArticleToTry($currentPost, $groupData);
            if ($currentPost === null) {
                break;
            }
        } while ($attempts++ <= 20);

        if (! $date) {
            return time();
        }

        $timestamp = strtotime($date);

        return $timestamp !== false ? $timestamp : time();
    }

    /**
     * Returns article number based on # of days.
     *
     * @param  int  $days  How many days back we want to go.
     * @param  array<string, mixed>  $data  Group data from usenet.
     *
     * @throws \Exception
     */
    public function daytopost(int $days, array $data): string
    {
        $goalTime = now()->subDays($days)->timestamp;

        $firstDate = $this->postdate($data['first'], $data);
        if ($goalTime < $firstDate) {
            return $data['first'];
        }

        $lastDate = $this->postdate($data['last'], $data);
        if ($goalTime > $lastDate) {
            return $data['last'];
        }

        if ($this->config->echoCli) {
            cli()->primary(
                'Searching for an approximate article number for group '.$data['group'].' '.$days.' days back.'
            );
        }

        return $this->binarySearchArticleByDate($goalTime, $data);
    }

    // ==================== Private Helper Methods ====================

    /**
     * The local postdate lookup needs the group id, but callers pass the NNTP
     * GROUP summary, which only carries the group name.
     *
     * @param  array<string, mixed>  $groupData
     */
    private function resolvePostdateGroupId(array $groupData): ?int
    {
        if (isset($groupData['id']) && is_numeric($groupData['id'])) {
            return (int) $groupData['id'];
        }

        $name = isset($groupData['group']) ? (string) $groupData['group'] : '';
        if ($name === '') {
            return null;
        }

        if (! array_key_exists($name, $this->groupIdsByName)) {
            $id = UsenetGroup::getIDByName($name);
            $this->groupIdsByName[$name] = $id === false ? null : (int) $id;
        }

        return $this->groupIdsByName[$name];
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @return array<string, mixed>
     */
    private function selectNntpGroup(array &$groupMySQL, NNTPService $nntp): ?array
    {
        $groupNNTP = $nntp->selectGroup($groupMySQL['name']);

        if (NNTPService::isError($groupNNTP)) {
            $groupNNTP = $nntp->dataError($nntp, $groupMySQL['name']);

            if (isset($groupNNTP['code']) && (int) $groupNNTP['code'] === 411) {
                UsenetGroup::disableIfNotExist($groupMySQL['id']);
            }

            if (NNTPService::isError($groupNNTP)) {
                return null;
            }
        }

        return $groupNNTP;
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @return array<string, mixed>
     */
    private function calculateArticleRange(array $groupMySQL, array $groupNNTP, int $maxHeaders): array
    {
        if ((int) $groupMySQL['last_record'] === 0) {
            return $this->calculateNewGroupRange($groupNNTP);
        }

        return $this->calculateExistingGroupRange($groupMySQL, $groupNNTP, $maxHeaders);
    }

    /**
     * @param  array<string, mixed>  $groupNNTP
     * @return array<string, mixed>
     */
    private function calculateNewGroupRange(array $groupNNTP): array
    {
        if ($this->config->newGroupScanByDays) {
            $first = (int) $this->daytopost($this->config->newGroupDaysToScan, $groupNNTP);
        } elseif ($groupNNTP['first'] >= ($groupNNTP['last'] - ($this->config->newGroupMessagesToScan + $this->config->messageBuffer))) {
            $first = (int) $groupNNTP['first'];
        } else {
            $first = (int) ($groupNNTP['last'] - ($this->config->newGroupMessagesToScan + $this->config->messageBuffer));
        }

        $leaveOver = $this->config->messageBuffer;
        $last = $groupLast = (int) ($groupNNTP['last'] - $leaveOver);

        if ($last < $first) {
            $last = $groupLast = $first;
        }

        $total = (int) ($groupLast - $first);
        $realTotal = (int) ($groupNNTP['last'] - $first);

        return [
            'first' => $first,
            'last' => $last,
            'groupLast' => $groupLast,
            'total' => $total,
            'realTotal' => $realTotal,
            'leaveOver' => $leaveOver,
            'isNew' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @return array<string, mixed>
     */
    private function calculateExistingGroupRange(array $groupMySQL, array $groupNNTP, int $maxHeaders): array
    {
        $first = (int) $groupMySQL['last_record'];
        $totalCount = (int) ($groupNNTP['last'] - $first);

        if ($totalCount > ($this->config->messageBuffer * 2)) {
            $leaveOver = (int) round($totalCount % $this->config->messageBuffer, 0, PHP_ROUND_HALF_DOWN) + $this->config->messageBuffer;
        } else {
            $leaveOver = (int) round($totalCount / 2, 0, PHP_ROUND_HALF_DOWN);
        }

        $last = $groupLast = (int) ($groupNNTP['last'] - $leaveOver);

        if ($last < $first) {
            $last = $groupLast = $first;
        }

        $total = (int) ($groupLast - $first);
        $realTotal = (int) ($groupNNTP['last'] - $first);

        // Apply max headers limit
        if ($maxHeaders > 0 && $maxHeaders < ($groupLast - $first)) {
            $groupLast = $last = (int) ($first + $maxHeaders);
            $total = (int) ($groupLast - $first);
        }

        return [
            'first' => $first,
            'last' => $last,
            'groupLast' => $groupLast,
            'total' => $total,
            'realTotal' => $realTotal,
            'leaveOver' => $leaveOver,
            'isNew' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @param  array<string, mixed>  $range
     */
    private function processArticleRange(array &$groupMySQL, array $groupNNTP, array $range): void
    {
        $first = (int) $range['first'];
        $last = (int) $range['last'];
        $groupLast = (int) $range['groupLast'];
        $done = false;

        while (! $done) {
            // Calculate chunk bounds
            if ($range['total'] > $this->config->messageBuffer) {
                $last = (int) min($first + $this->config->messageBuffer, $groupLast);
            }

            $first++;

            if ($this->config->echoCli) {
                cli()->header(
                    PHP_EOL.'Getting '.number_format($last - $first + 1).' articles ('.number_format($first).
                    ' to '.number_format($last).') from '.$groupMySQL['name'].' - ('.
                    number_format($groupLast - $last).' articles in queue).'
                );
            }

            // Scan this chunk
            $scanSummary = $this->scan($groupMySQL, $first, $last);

            // Update group record
            $this->updateGroupAfterScan($groupMySQL, $groupNNTP, $scanSummary, $last);

            if ($last === $groupLast) {
                $done = true;
            } else {
                $first = $last;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @param  array<string, mixed>  $scanSummary
     */
    private function updateGroupAfterScan(array &$groupMySQL, array $groupNNTP, array $scanSummary, int $last): void
    {
        if (! empty($scanSummary)) {
            // New group - update first record
            if ($groupMySQL['first_record_postdate'] === null && (int) $groupMySQL['first_record'] === 0) {
                $groupMySQL['first_record'] = $scanSummary['firstArticleNumber'];
                $firstArticleTimestamp = isset($scanSummary['firstArticleDate'])
                    ? strtotime($scanSummary['firstArticleDate'])
                    : $this->postdate($groupMySQL['first_record'], $groupNNTP);
                $groupMySQL['first_record_postdate'] = $firstArticleTimestamp !== false ? $firstArticleTimestamp : time();

                UsenetGroup::query()->where('id', $groupMySQL['id'])->update([
                    'first_record' => $scanSummary['firstArticleNumber'],
                    'first_record_postdate' => Carbon::createFromTimestamp($groupMySQL['first_record_postdate'], date_default_timezone_get()),
                ]);
            }

            $lastArticleTimestamp = isset($scanSummary['lastArticleDate'])
                ? strtotime($scanSummary['lastArticleDate'])
                : $this->postdate($scanSummary['lastArticleNumber'], $groupNNTP);
            $lastArticleDate = $lastArticleTimestamp !== false ? $lastArticleTimestamp : time();

            UsenetGroup::query()->where('id', $groupMySQL['id'])->update([
                'last_record' => $scanSummary['lastArticleNumber'],
                'last_record_postdate' => Carbon::createFromTimestamp($lastArticleDate, date_default_timezone_get()),
                'last_updated' => now(),
            ]);
        } else {
            UsenetGroup::query()->where('id', $groupMySQL['id'])->update([
                'last_record' => $last,
                'last_updated' => now(),
            ]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function downloadHeaders(bool $partRepair): ?array
    {
        $nntp = $this->getNntp();

        if ($partRepair) {
            $headers = $nntp->getOverview($this->first.'-'.$this->last, true, false);
        } else {
            $headers = $nntp->getXOVER($this->first.'-'.$this->last);
        }

        if (NNTPService::isError($headers) || ! \is_array($headers)) {
            if ($partRepair) {
                return null;
            }

            // Retry without compression
            if (! $nntp->reconnectForOverview()) {
                return null;
            }

            if (! is_array($nntp->selectGroup($this->groupMySQL['name'], false, true))) {
                return null;
            }
            $headers = $nntp->getXOVER($this->first.'-'.$this->last);
            $nntp->enableCompression();

            if (NNTPService::isError($headers) || ! \is_array($headers)) {
                if (\is_object($headers) && isset($headers->code, $headers->message)) {
                    $message = ((int) $headers->code === 0 ? 'Unknown error' : $headers->message);
                    $this->log("Code {$headers->code}: $message\nSkipping group: {$this->groupMySQL['name']}", __FUNCTION__, 'error');
                } else {
                    $this->log("Unknown error\nSkipping group: {$this->groupMySQL['name']}", __FUNCTION__, 'error');
                }

                return null;
            }
        }

        return $headers;
    }

    /**
     * @param  array<int, int|string>  $headersNotInserted
     */
    private function handlePartRepairTracking(array $headersNotInserted): void
    {
        $notInsertedCount = \count($headersNotInserted);
        if ($notInsertedCount > 0) {
            $this->missedPartHandler->addMissingParts($headersNotInserted, $this->groupMySQL['id']);
            $this->log($notInsertedCount.' articles failed to insert!', __FUNCTION__, 'warning');
        }

        // Find missing article numbers without materialising range($first, $last)
        // and a second array_diff() copy. Flush bounded batches directly.
        $missing = [];
        $notReceivedCount = 0;
        for ($number = $this->first; $number <= $this->last; $number++) {
            if (isset($this->headersReceived[$number])) {
                continue;
            }
            $missing[] = $number;
            $notReceivedCount++;
            if (\count($missing) >= $this->config->sqlChunkSize) {
                $this->missedPartHandler->addMissingParts($missing, $this->groupMySQL['id']);
                $missing = [];
            }
        }
        if ($missing !== []) {
            $this->missedPartHandler->addMissingParts($missing, $this->groupMySQL['id']);
        }

        if ($notReceivedCount > 0 && $this->config->echoCli) {
            cli()->alternate(
                'Server did not return '.$notReceivedCount.' articles from '.$this->groupMySQL['name'].'.'
            );
        }
    }

    /**
     * @param  array<int, \stdClass>  $missingParts
     * @return list<array{partfrom: mixed, partto: mixed, partlist: list<mixed>}>
     */
    private function groupMissingPartsIntoRanges(array $missingParts): array
    {
        $ranges = [];
        $partList = [];
        $firstPart = $lastNum = $missingParts[0]->numberid;

        foreach ($missingParts as $part) {
            if (($part->numberid - $firstPart) > ($this->config->messageBuffer / 4)) {
                $ranges[] = [
                    'partfrom' => $firstPart,
                    'partto' => $lastNum,
                    'partlist' => $partList,
                ];
                $firstPart = $part->numberid;
                $partList = [];
            }
            $partList[] = $part->numberid;
            $lastNum = $part->numberid;
        }

        $ranges[] = [
            'partfrom' => $firstPart,
            'partto' => $lastNum,
            'partlist' => $partList,
        ];

        return $ranges;
    }

    /**
     * @param  array<string, mixed>  $groupData
     * @return list<array<string, mixed>>
     */
    private function getNextArticleToTry(int $currentPost, array $groupData): ?int
    {
        if (abs($currentPost - $groupData['first']) > abs($groupData['last'] - $currentPost)) {
            $tempPost = (int) round($currentPost / (random_int(1005, 1012) / 1000), 0, PHP_ROUND_HALF_UP);
            if ($tempPost < $groupData['first']) {
                $tempPost = $groupData['first'];
            }
        } else {
            $tempPost = (int) round((random_int(1005, 1012) / 1000) * $currentPost, 0, PHP_ROUND_HALF_UP);
            if ($tempPost > $groupData['last']) {
                $tempPost = $groupData['last'];
            }
        }

        // If we got the same article number, give up
        if ($tempPost === $currentPost) {
            return null;
        }

        return $tempPost;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function binarySearchArticleByDate(int $goalTime, array $data): string
    {
        $wantedArticle = (int) round(($data['last'] + $data['first']) / 2);
        $aMax = $data['last'];
        $aMin = $data['first'];
        $oldArticle = $articleTime = null;

        while (true) {
            if ($wantedArticle <= $data['first'] || $wantedArticle >= $data['last']) {
                break;
            }

            $reallyOldArticle = $oldArticle;
            $oldArticle = $wantedArticle;

            $articleTime = $this->postdate($wantedArticle, $data);

            if (! $articleTime) {
                $wantedArticle = random_int($aMin, $aMax);
                $articleTime = $this->postdate($wantedArticle, $data);
            }

            if ($articleTime < $goalTime) {
                $aMin = $oldArticle;
                $wantedArticle = (int) round(($aMax + $oldArticle) / 2);
                if ($this->config->echoCli) {
                    echo '-';
                }
            } elseif ($articleTime > $goalTime) {
                $aMax = $oldArticle;
                $wantedArticle = (int) round(($aMin + $oldArticle) / 2);
                if ($this->config->echoCli) {
                    echo '+';
                }
            } else {
                break;
            }

            if ($reallyOldArticle === $wantedArticle && ($goalTime - $articleTime) <= 0) {
                break;
            }
        }

        if ($this->config->echoCli) {
            $goalCarbon = Carbon::createFromTimestamp($goalTime, date_default_timezone_get());
            $articleCarbon = Carbon::createFromTimestamp($articleTime, date_default_timezone_get());
            $diffDays = $goalCarbon->diffInDays($articleCarbon, true);
            cli()->primary(
                PHP_EOL.'Found article #'.$wantedArticle.' which has a date of '.date('r', $articleTime).
                ', vs wanted date of '.date('r', $goalTime).'. Difference from goal is '.$diffDays.' days.'
            );
        }

        return (string) $wantedArticle;
    }

    // ==================== Output Methods ====================

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @param  array<string, mixed>  $range
     */
    private function outputNoNewArticles(array $groupMySQL, array $groupNNTP, array $range): void
    {
        if ($this->config->echoCli) {
            cli()->primary(
                'No new articles for '.$groupMySQL['name'].' (first '.number_format((int) $range['first']).
                ', last '.number_format((int) $range['last']).', grouplast '.number_format((int) $groupMySQL['last_record']).
                ', total '.number_format((int) $range['total']).")\n".'Server oldest: '.number_format((int) $groupNNTP['first']).
                ' Server newest: '.number_format((int) $groupNNTP['last']).' Local newest: '.number_format((int) $groupMySQL['last_record'])
            );
        }
    }

    /**
     * @param  array<string, mixed>  $groupMySQL
     * @param  array<string, mixed>  $groupNNTP
     * @param  array<string, mixed>  $range
     */
    private function outputNewArticlesInfo(array $groupMySQL, array $groupNNTP, array $range): void
    {
        if (! $this->config->echoCli) {
            return;
        }

        $message = $range['isNew']
            ? 'New group '.$groupNNTP['group'].' starting with '.
              ($this->config->newGroupScanByDays
                  ? $this->config->newGroupDaysToScan.' days'
                  : number_format($this->config->newGroupMessagesToScan).' messages').' worth.'
            : 'Group '.$groupNNTP['group'].' has '.number_format((int) $range['realTotal']).' new articles.';

        cli()->primary(
            $message.
            ' Leaving '.number_format((int) $range['leaveOver']).
            " for next pass.\nServer oldest: ".number_format((int) $groupNNTP['first']).
            ' Server newest: '.number_format((int) $groupNNTP['last']).
            ' Local newest: '.number_format((int) $groupMySQL['last_record'])
        );
    }

    private function outputHeaderInitial(): void
    {
        cli()->primary(
            'Received '.\count($this->headersReceived).
            ' articles of '.number_format($this->last - $this->first + 1).' requested, '.
            $this->headersBlackListed.' blacklisted, '.$this->notYEnc.' not yEnc, '.
            $this->headersCrossPosted.' owned by another group.'
        );
    }

    private function outputHeaderDuration(): void
    {
        if (! $this->config->echoCli) {
            return;
        }

        $currentMicroTime = now();
        cli()->alternateOver(number_format($this->timeHeaders, 2).'s').
        cli()->primaryOver(' to download articles, ').
        cli()->alternateOver(number_format($this->timeCleaning, 2).'s').
        cli()->primaryOver(' to process collections, ').
        cli()->alternateOver(number_format($this->timeInsert, 2).'s').
        cli()->primaryOver(' to insert binaries/parts, ').
        cli()->alternateOver(number_format($currentMicroTime->diffInSeconds($this->startPR, true), 2).'s').
        cli()->primaryOver(' for part repair, ').
        cli()->alternateOver(number_format($currentMicroTime->diffInSeconds($this->startLoop, true), 2).'s').
        cli()->primary(' total.');
    }

    // ==================== Logging Methods ====================

    private function log(string $message, string $method, string $color): void
    {
        if ($this->config->echoCli) {
            cli()->$color($message.' ['.__CLASS__."::$method]");
        }
    }

    private function logError(string $message): void
    {
        if ($this->config->echoCli) {
            cli()->error($message);
        }
        if (config('app.debug')) {
            Log::error($message);
        }
    }
}
