<?php

declare(strict_types=1);

namespace App\Services\Yenc;

use App\Services\NNTP\NNTPService;
use App\Services\YencService;

/** One budget for the entire group repair pass, including every child. */
final class RepairBatch
{
    public const LIMIT = 200;
    public const BYTES = 67108864;
    private int $remaining = self::BYTES;
    private int $count = 0;
    private ?NNTPService $client = null;
    private ?ArticlePool $pool = null;
    private int $width = 1;
    private int $parallel = 0;
    private int $failures = 0;
    private bool $byteLimited = false;
    private bool $requestLimited = false;
    public array $diagnostics = [];

    public function metrics(): array
    {
        return ['Gepruefte Anfragen' => $this->count, 'Reservierte Bytes' => self::BYTES - $this->remaining,
            'Parallele Batches' => $this->parallel, 'Workerfehler' => $this->failures,
            'Batch mit Byte-Limit' => (int) $this->byteLimited, 'Batch mit Anfragelimit' => (int) $this->requestLimited,
            'Batch mit Anfragen' => (int) ($this->count > 0)];
    }

    public function __construct(int $connections, private int $groupId = 53, private bool $diagnose = false)
    {
        if ($connections >= 50 && PHP_SAPI === 'cli' && function_exists('proc_open')) {
            $this->width = 4;
        }
    }

    /** Reserve before dispatch. Failed or interrupted requests are never refunded. */
    public function reserve(int $bytes): int
    {
        if ($bytes < 1 || $bytes > 2097152) {
            return -1;
        }
        $limit = $bytes + 8192;
        if ($this->count >= self::LIMIT) {
            $this->requestLimited = true;
            return 0;
        }
        if ($limit > $this->remaining) {
            $this->byteLimited = true;
            return 0;
        }
        $this->count++;
        $this->remaining -= $limit;

        return $limit;
    }

    /** Only the parent stores data. Each child returns a verified key or a reason. */
    public function check(array $candidates, array $conflicts): iterable
    {
        $jobs = [];
        foreach ($candidates as $number => $header) {
            $limit = $this->reserve((int) $header['Bytes']);
            if ($limit <= 0) {
                yield $number => $limit === 0 ? 'Prueflimit' : 'Artikelgroesse unzulaessig';
                continue;
            }
            $jobs[$number] = json_encode([trim($header['Message-ID']), $limit, $conflicts[$number][2],
                base64_encode($header['From'] ?? ''), base64_encode($header['matches'][1]),
                (int) $header['matches'][2], (int) $header['matches'][3], $this->groupId, $this->diagnose], JSON_THROW_ON_ERROR);
            if (count($jobs) === $this->width) {
                yield from $this->dispatch($jobs);
                $jobs = [];
            }
        }
        if ($jobs) {
            yield from $this->dispatch($jobs);
        }
    }

    private function dispatch(array $jobs): iterable
    {
        try {
            if (count($jobs) === 1) {
                $results = [$this->probe(reset($jobs))];
            } else {
                $this->pool ??= new ArticlePool($this->width, [PHP_BINARY, '-r',
                    'require $argv[1]."/vendor/autoload.php"; $app=require $argv[1]."/bootstrap/app.php";'
                    .'$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();'
                    .'App\Services\Yenc\RepairBatch::worker();', base_path()]);
                $results = $this->pool->fetch(array_values($jobs), $this->probe(...));
                $this->parallel++;
            }
        } catch (\Throwable) {
            $this->failures++;
            $this->pool?->close();
            $this->pool = null;
            $this->width = 1;
            $results = [];
        }
        foreach (array_keys($jobs) as $i => $number) {
            if ($this->diagnose) {
                $code = $results[$i]['code'] ?? 'y_worker';
                $this->diagnostics[$code] = ($this->diagnostics[$code] ?? 0) + 1;
            }
            yield $number => $results[$i]['entry'] ?? 'Prueffehler';
        }
    }

    public static function worker(): void
    {
        if (!config('nntmux.german_video_only')) {
            return;
        }
        $batch = new self(1);
        try {
            while (($line = fgets(STDIN)) !== false) {
                $job = base64_decode(trim($line), true);
                if (!$job) {
                    break;
                }
                fwrite(STDOUT, json_encode($batch->probe($job), JSON_THROW_ON_ERROR)."\n");
                fflush(STDOUT);
            }
        } finally {
            $batch->close();
        }
    }

    private function probe(string $job): array
    {
        [$id, $limit, $stored, $poster, $subject, $slot, $total, $group, $diagnose] = json_decode($job, true, 8, JSON_THROW_ON_ERROR);
        $result = ['mid' => hash('sha256', $job), 'bytes' => 0, 'code'=>'y_fetch', 'entry' => 'Abruf fehlgeschlagen'];
        try {
            if (!$this->client) {
                $client = new NNTPService;
                if ($client->doConnect(false, (bool) config('nntmux_nntp.use_alternate_nntp_server')) !== true) {
                    return $result;
                }
                $this->client = $client;
            }
            $raw = $this->client->conflictBody($id, $limit);
            if ($raw === null || $raw === '') {
                $this->disconnect();
                return $result;
            }
            $result['bytes'] = strlen($raw);
            $header = ['From' => base64_decode($poster), 'matches' => ['', base64_decode($subject), $slot, $total]];
            [$key, $code] = TotalConflict::assess($header, $group, $stored, $raw, app(YencService::class), $diagnose);
            $result['code'] = $code;
            $result['entry'] = $key ?? ($diagnose ? $code : 'Nicht eindeutig');
        } catch (\LengthException) {
            $this->disconnect();
            $result['code'] = 'y_wire_limit';
            $result['entry'] = 'Prueffehler';
        } catch (\Throwable) {
            $this->disconnect();
            $result['code'] = 'y_worker';
            $result['entry'] = 'Prueffehler';
        }

        return $result;
    }

    private function disconnect(): void
    {
        try {
            $this->client?->doQuit();
        } catch (\Throwable) {
            // A short or oversized body may already have closed the socket.
        }
        $this->client = null;
    }

    public function close(): void
    {
        $this->pool?->close();
        $this->disconnect();
    }
}
