<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use App\Support\SqlError;
use App\Support\SubjectFileCounter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates the header storage process.
 *
 * This service coordinates the CollectionHandler, BinaryHandler, PartHandler,
 * and HeaderStorageTransaction to store parsed headers into the database.
 */
final class HeaderStorageService
{
    private const int LOCK_RETRY_MAX = 10;

    private bool $busyWriter = false;

    public static function coordinateGroup(string $name): bool
    {
        return in_array($name, ['alt.binaries.hdtv', 'alt.binaries.hdtv.german'], true);
    }

    private CollectionHandler $collectionHandler;

    private BinaryHandler $binaryHandler;

    private PartHandler $partHandler;

    private BinariesConfig $config;

    private ?CompanionImageMatcher $companionImages;

    /** @var array<int, int|string> Article numbers that failed to insert */
    private array $failedInserts = [];

    /** @var array<int|string, string> Reasons for the current store call only. */
    private array $failureReasons = [];

    private array $conflicts = [];

    private array $wishNames = [];
    private ?WantedQueue $wantedQueue = null;

    public function totalConflict(int|string $number): ?array
    {
        return $this->failureReason($number) === 'Binary stored total mismatch'
            ? ($this->conflicts[$number] ?? null) : null;
    }

    private ?\Throwable $lastStorageException = null;

    public function __construct(
        ?CollectionHandler $collectionHandler = null,
        ?BinaryHandler $binaryHandler = null,
        ?PartHandler $partHandler = null,
        ?BinariesConfig $config = null
    ) {
        $this->config = $config ?? BinariesConfig::fromSettings();
        $this->collectionHandler = $collectionHandler ?? new CollectionHandler(sqlChunkSize: $this->config->sqlChunkSize);
        $this->binaryHandler = $binaryHandler ?? new BinaryHandler($this->config->sqlChunkSize);
        $this->partHandler = $partHandler ?? new PartHandler(
            $this->config->sqlChunkSize,
            true
        );
        $this->companionImages = $this->config->companionImages
            ? new CompanionImageMatcher($this->collectionHandler->cleaning())
            : null;
    }

    /**
     * Store parsed headers to the database.
     *
     * @param  array<int, array<string, mixed>>  $headers  Parsed headers with 'matches' already populated
     * @param  array<string, mixed>  $groupMySQL  Group info from database
     * @param  bool  $addToPartRepair  Caller repair mode; failures are returned in every mode
     * @return array<int, int|string> Article numbers that failed to insert
     */
    public function store(array $headers, array $groupMySQL, bool $addToPartRepair = true): array
    {
        $this->failureReasons = [];
        $this->conflicts = [];
        if (empty($headers)) {
            return [];
        }

        $this->failedInserts = [];

        // Matched over the whole scan, so an image and its upload may sit in different chunks.
        foreach ($this->companionImages?->match($headers, (string) $groupMySQL['name']) ?? [] as $image => $sibling) {
            $headers[$image][CompanionImageMatcher::COLLECTION_SOURCE] = $headers[$sibling];
        }

        // Header and SQL chunking are configured independently, but both are
        // clamped by BinariesConfig so generated statements remain bounded.
        $chunkSize = max(1, $this->config->headerChunkSize);

        // Walk the array with offset slicing instead of array_chunk() so we
        // don't materialize every chunk simultaneously in memory.
        $total = \count($headers);
        for ($offset = 0; $offset < $total; $offset += $chunkSize) {
            $chunk = \array_slice($headers, $offset, $chunkSize);
            $validHeaders = [];
            $rejections = [];
            foreach ($chunk as $header) {
                $reason = PartHandler::validationError($header);
                if ($reason === null) {
                    $validHeaders[] = $header;

                    continue;
                }

                $rejections[$reason] = ($rejections[$reason] ?? 0) + 1;
                if (isset($header['Number'])) {
                    $this->failureReasons[$header['Number']] = $reason;
                    $this->failedInserts[] = $header['Number'];
                }
            }
            if ($rejections !== []) {
                Log::warning('Invalid binary headers rejected', [
                    'groups_id' => $groupMySQL['id'],
                    'article_count' => array_sum($rejections),
                    'reasons' => $rejections,
                ]);
            }
            if ($validHeaders !== []) {
                $this->storeChunk($validHeaders, $groupMySQL, $addToPartRepair);
            }
            unset($chunk);
        }

        return array_values(array_unique($this->failedInserts));
    }

    public function failureReason(int|string $number): string
    {
        return $this->failureReasons[$number] ?? 'Segment nicht gespeichert';
    }

    /**
     * Store one bounded header chunk inside its own transaction.
     *
     * @param  array<int, array<string, mixed>>  $headers
     * @param  array<string, mixed>  $groupMySQL
     */
    private function coordinatedAttempt(array $headers, array $groupMySQL, bool $addToPartRepair): bool
    {
        $this->busyWriter = false;
        // Only serialize writes within each hot group. Never hold the lock during NNTP.
        // The normal transaction and retry path also works without advisory locks.
        $held = false;
        if (self::coordinateGroup((string) ($groupMySQL['name'] ?? ''))
            && getenv('NNTMUX_DE_FAST') === '1' && config('nntmux.german_video_only')
            && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && DB::transactionLevel() === 0) {
            $key = 'nntmux:headers:'.(int) $groupMySQL['id'];
            try {
                $acquired = DB::selectOne('SELECT GET_LOCK(?, 1) AS acquired', [$key], false)->acquired;
                $held = (int) $acquired === 1;
                if ($acquired !== null && (int) $acquired === 0) {
                    $this->lastStorageException = null;
                    $this->busyWriter = true;
                    return false;
                }
            } catch (\Illuminate\Database\QueryException) {
                // Unsupported by some database proxies.
            }
        }
        try {
            return $this->storeChunkAttempt($headers, $groupMySQL, $addToPartRepair);
        } finally {
            if ($held) {
                try {
                    DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$key], false);
                } catch (\Throwable) {
                    DB::disconnect();
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $headers
     * @param  array<string, mixed>  $groupMySQL
     */
    private function storeChunk(array $headers, array $groupMySQL, bool $addToPartRepair): void
    {
        $attempt = 0;
        do {
            $failedInsertCount = \count($this->failedInserts);
            if ($this->coordinatedAttempt($headers, $groupMySQL, $addToPartRepair)) {
                return;
            }

            $attempt++;
            if ($this->busyWriter && $attempt >= self::LOCK_RETRY_MAX) {
                foreach ($headers as $header) {
                    $this->failedInserts[] = $header['Number'];
                    $this->failureReasons[$header['Number']] = 'Writer lock timeout';
                }
                return;
            }
            if ($attempt >= self::LOCK_RETRY_MAX || (!$this->busyWriter && !$this->isTransientLockError($this->lastStorageException))) {
                $reason = $this->isTransientLockError($this->lastStorageException)
                    ? 'Lock retries exhausted' : 'Transaction rollback';
                $error = $this->lastStorageException;
                if ($error instanceof \PDOException && isset($error->errorInfo[1])) {
                    $reason .= ' DB '.(int) $error->errorInfo[1];
                }
                foreach ($headers as $header) {
                    if (isset($header['Number'])) {
                        $this->failureReasons[$header['Number']] = $reason;
                    }
                }
                if ($this->lastStorageException !== null) {
                    Log::error('Binary header storage chunk rolled back', [
                        'groups_id' => $groupMySQL['id'],
                        'article_count' => \count($headers),
                        'attempts' => $attempt,
                        'reason' => $this->isTransientLockError($this->lastStorageException)
                            ? 'Lock retries exhausted' : 'Storage failed',
                        'exception' => $this->lastStorageException::class,
                        'code' => $this->lastStorageException->getCode(),
                    ]);
                }

                return;
            }

            if (getenv('NNTMUX_DE_FAST') === '1' && config('nntmux.german_video_only')) {
                \App\Support\VideoFilterStats::event('DB-Retry', (int) $groupMySQL['id'],
                    $this->busyWriter ? 'writer_busy' : 'transaction_retry');
            }
            $this->failedInserts = array_slice($this->failedInserts, 0, $failedInsertCount);
            // Jitter prevents parallel workers from repeatedly retrying in lockstep.
            usleep(random_int(25, min(750, 75 * $attempt)) * 1000);
        } while (true);
    }

    /**
     * @param  array<int, array<string, mixed>>  $headers
     * @param  array<string, mixed>  $groupMySQL
     */
    private function storeChunkAttempt(array $headers, array $groupMySQL, bool $addToPartRepair): bool
    {
        $this->lastStorageException = null;
        $this->wishNames = [];
        $this->collectionHandler->reset();
        $this->binaryHandler->reset();
        $this->partHandler->reset();
        $this->partHandler->setAddToPartRepair($addToPartRepair);

        $chunkNumbers = [];
        foreach ($headers as $header) {
            if (isset($header['Number']) && (\is_int($header['Number']) || \is_string($header['Number']))) {
                $chunkNumbers[] = $header['Number'];
            }
        }

        // Create transaction
        $transaction = new HeaderStorageTransaction(
            $this->collectionHandler,
            $this->binaryHandler
        );

        $transaction->begin();

        try {
            $this->processHeaderChunk($headers, $groupMySQL, $transaction);

            // Flush remaining parts
            if (! $transaction->hasErrors() && $this->partHandler->hasPending()) {
                if (! $this->partHandler->flush()) {
                    $transaction->markError();
                }
            }

            // Flush binary aggregate updates
            if (! $transaction->hasErrors()) {
                // A repeat header can raise the expected count without inserting a new segment.
                $touchedBinaryIds = [...$this->partHandler->getTouchedBinaryIds(), ...$this->binaryHandler->expandedBinaryIds];
                if (! $this->binaryHandler->refreshAggregates(
                    $touchedBinaryIds,
                    $this->config->sqlChunkSize
                )) {
                    $transaction->markError();
                }
                // Unchanged collections only need their last_seen_at refreshed.
                $changedCollectionIds = $this->binaryHandler->collectionIdsForBinaries($touchedBinaryIds);
                if (! $transaction->hasErrors() && ! $this->collectionHandler->refreshAggregates(
                    $changedCollectionIds,
                    $this->config->sqlChunkSize
                )) {
                    $transaction->markError();
                }
                if (! $transaction->hasErrors() && ! $this->collectionHandler->touchLastSeen(
                    array_values(array_diff($this->collectionHandler->getAllIds(), $changedCollectionIds)),
                    $this->config->sqlChunkSize
                )) {
                    $transaction->markError();
                }
            }

        } catch (\Throwable $e) {
            $this->lastStorageException = $e;
            $transaction->markError();
        }

        // Finish transaction
        if (! $transaction->finish()) {
            $this->lastStorageException ??= $transaction->getLastException()
                ?? $this->partHandler->getLastException()
                ?? $this->binaryHandler->getLastException()
                ?? $this->collectionHandler->getLastException();
            $this->failedInserts = array_merge(
                $this->failedInserts,
                $chunkNumbers,
                $this->partHandler->getFailedNumbers()
            );

            return false;
        }

        $this->collectionHandler->markCommitted();
        if ($this->wishNames) {
            ($this->wantedQueue ??= new WantedQueue)->observe($groupMySQL, $this->wishNames);
        }
        $this->failedInserts = array_merge(
            $this->failedInserts,
            $this->partHandler->getFailedNumbers()
        );

        return true;
    }

    private function isTransientLockError(?\Throwable $exception): bool
    {
        return $exception !== null && SqlError::isTransientLock($exception);
    }

    /**
     * @param  array<int, array<string, mixed>>  $headers
     * @param  array<string, mixed>  $groupMySQL
     */
    private function processHeaderChunk(array $headers, array $groupMySQL, HeaderStorageTransaction $transaction): void
    {
        $totalFilesByIndex = [];
        $fileNumbersByIndex = [];

        foreach ($headers as $index => $header) {
            [$fileNumber, $totalFiles] = $this->extractFileNumberAndTotal($header);
            $fileNumbersByIndex[$index] = $fileNumber;
            $totalFilesByIndex[$index] = $totalFiles;
        }

        $collectionIds = $this->collectionHandler->getOrCreateCollections(
            $headers,
            $groupMySQL['id'],
            $groupMySQL['name'],
            $totalFilesByIndex,
            $transaction->getBatchNoise()
        );

        // getOrCreateCollections() also locks the chunk's collections, in id order.
        if ($this->collectionHandler->getLastException() !== null) {
            // A SQL error may have rolled the transaction back server-side
            // (e.g. deadlock), so the whole chunk must fail and be retried.
            $transaction->markError();

            return;
        }

        $skipped = 0;
        $binaryRecords = [];
        foreach ($headers as $index => $header) {
            if (! isset($collectionIds[$index])) {
                $this->skipUnresolvedHeader($header, 'Collection unresolved');
                $skipped++;

                continue;
            }

            $binaryRecords[$index] = [
                'header' => $header,
                'collection_id' => $collectionIds[$index],
                'file_number' => $fileNumbersByIndex[$index],
            ];
        }

        $binaryIds = $this->binaryHandler->getOrCreateBinaries($binaryRecords, $groupMySQL['id']);
        if ($this->binaryHandler->getLastException() !== null) {
            $transaction->markError();

            return;
        }

        $observe = WantedQueue::enabled();
        foreach ($binaryRecords as $index => $record) {
            $header = $record['header'];
            if (! isset($binaryIds[$index])) {
                $conflict = $this->binaryHandler->totalConflict($index);
                if ($conflict !== null && isset($header['Number'])) {
                    $this->conflicts[$header['Number']] = [(int) $header['Number'], ...$conflict,
                        (int) $header['matches'][2], (int) $header['matches'][3]];
                }
                $this->skipUnresolvedHeader($header, $this->binaryHandler->unresolvedReason($index));
                $skipped++;

                continue;
            }

            if ($observe) {
                // A verified name only prioritizes the original collection.
                $this->wishNames[$header['_episodeHint'] ?? $header['matches'][1]] = $record['collection_id'];
            }
            if (! $this->partHandler->addPart($binaryIds[$index], $header)) {
                $this->markHeaderFailed($header, $transaction);
                return;
            }
        }

        if ($skipped > 0) {
            Log::warning('Binary headers skipped: collection or binary could not be resolved', [
                'groups_id' => $groupMySQL['id'],
                'article_count' => $skipped,
                'chunk_size' => \count($headers),
            ]);
        }
    }

    /**
     * Report one header as failed without rolling back the rest of its chunk.
     *
     * @param  array<string, mixed>  $header
     */
    private function skipUnresolvedHeader(array $header, string $reason): void
    {
        if (isset($header['Number']) && (\is_int($header['Number']) || \is_string($header['Number']))) {
            $this->failureReasons[$header['Number']] = $reason;
            $this->failedInserts[] = $header['Number'];
        }
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array{0: int, 1: int}
     */
    private function extractFileNumberAndTotal(array $header): array
    {
        $counter = SubjectFileCounter::parse((string) $header['matches'][1]);

        return $counter === null ? [0, 0] : [$counter['filenumber'], $counter['totalfiles']];
    }

    /** @param  array<string, mixed>  $header */
    private function markHeaderFailed(array $header, HeaderStorageTransaction $transaction): void
    {
        $transaction->markError();
        if (isset($header['Number']) && (\is_int($header['Number']) || \is_string($header['Number']))) {
            $this->failedInserts[] = $header['Number'];
        }
    }
}
