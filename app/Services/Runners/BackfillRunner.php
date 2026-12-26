<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Services\Backfill\GroupBackfillWindow;
use App\Services\Configuration\ConfigurationProvider;
use App\Services\Yenc\GroupYield;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BackfillRunner extends BaseRunner
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function backfill(array $options = []): void
    {
        if (config('nntmux.german_video_only')) {
            $this->runGroupWindows(false, (int) ($options[0] ?? 0));

            return;
        }

        $select = 'SELECT name';
        if (($options[0] ?? false) !== false) {
            $select .= ', '.$options[0].' AS max';
        }
        $select .= ' FROM usenet_groups WHERE backfill = 1';
        $work = DB::select($select);

        $maxProcesses = (int) app(ConfigurationProvider::class)->ingestion()->backfillThreads;

        $count = count($work);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($work as $group) {
                $commands[] = [PHP_BINARY, base_path('artisan'), 'update:backfill', (string) $group->name, ...(isset($group->max) ? [(string) $group->max] : [])];
            }
            $this->runStreamingCommands($commands, $maxProcesses, 'backfill');

            return;
        }

        $this->headerStart('backfill', $count, $maxProcesses);

        // Build commands array for parallel execution
        $commands = [];
        foreach ($work as $group) {
            $commands[$group->name] = [PHP_BINARY, base_path('artisan'), 'update:backfill', (string) $group->name, ...(isset($group->max) ? [(string) $group->max] : [])];
        }

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands($commands, $maxProcesses);

        foreach ($results as $groupName => $output) {
            echo $output;
            cli()->primary('Backfilled group '.$groupName);
        }
    }

    public function safeBackfill(): void
    {
        // make sure short_groups is up-to-date - Updated to use new script location (modernized)
        $this->executeCommand([PHP_BINARY, base_path('artisan'), 'groups:update']);

        if (config('nntmux.german_video_only')) {
            $this->runGroupWindows(true);

            return;
        }

        $backfill_qty = (int) app(ConfigurationProvider::class)->ingestion()->backfillQuantity;
        $backfill_order = (int) app(ConfigurationProvider::class)->ingestion()->backfillOrder;
        $backfill_days = (int) app(ConfigurationProvider::class)->ingestion()->backfillDaysMode;
        $maxMessages = (int) app(ConfigurationProvider::class)->ingestion()->maxMessages;
        $threads = (int) app(ConfigurationProvider::class)->ingestion()->backfillThreads;

        $orderby = match ($backfill_order) {
            1 => 'ORDER BY first_record_postdate DESC',
            2 => 'ORDER BY first_record_postdate ASC',
            3 => 'ORDER BY name ASC',
            4 => 'ORDER BY name DESC',
            5 => 'ORDER BY a.last_record DESC',
            default => 'ORDER BY a.last_record ASC',
        };

        $backfilldays = '0';
        if ($backfill_days === 1) {
            $backfilldays = 'g.backfill_target';
        } elseif ($backfill_days === 2) {
            try {
                $safeDate = app(ConfigurationProvider::class)->ingestion()->safeBackfillDate;
                if (! empty($safeDate)) {
                    $backfilldays = (string) now()->diffInDays(Carbon::parse($safeDate), true);
                }
            } catch (\Exception) {
                $backfilldays = '0';
            }
        }

        $sql = 'SELECT g.name,
                g.first_record AS our_first,
                MAX(a.first_record) AS their_first,
                MAX(a.last_record) AS their_last
            FROM usenet_groups g
            INNER JOIN short_groups a ON g.name = a.name
            WHERE g.first_record IS NOT NULL
            AND g.first_record_postdate IS NOT NULL
            AND g.backfill = 1
            AND (NOW() - INTERVAL '.$backfilldays.' DAY ) < g.first_record_postdate
            GROUP BY a.name, a.last_record, g.name, g.first_record
            '.$orderby.' LIMIT 1';

        $data = DB::select($sql);

        $groupName = '';
        $count = 0;
        if (! empty($data) && isset($data[0]->name)) {
            $groupName = $data[0]->name;
            $count = ($data[0]->our_first - $data[0]->their_first);
        }

        if ($count <= 0) {
            $this->headerNone();
            if (config('nntmux.echocli') && $groupName !== '') {
                cli()->primary('No backfill needed for group '.$groupName);
            }

            return;
        }

        $getEach = ($count > ($backfill_qty * $threads))
            ? (int) ceil(($backfill_qty * $threads) / $maxMessages)
            : (int) ceil($count / $maxMessages);

        $queues = [];
        for ($i = 0; $i <= $getEach - 1; $i++) {
            $queues[$i] = sprintf('get_range  backfill  %s  %s  %s  %s', $groupName, $data[0]->our_first - $i * $maxMessages - $maxMessages, $data[0]->our_first - $i * $maxMessages - 1, $i + 1);
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($queues as $queue) {
                $commands[] = $this->buildDnrCommand($queue);
            }
            $this->runStreamingCommands($commands, $threads, 'safe_backfill');

            return;
        }

        $this->headerStart('safe_backfill', count($queues), $threads);

        // Build commands array for parallel execution
        $commands = [];
        foreach ($queues as $idx => $queue) {
            $commands[$idx] = $this->buildDnrCommand($queue);
        }

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands($commands, $threads);

        foreach ($results as $idx => $output) {
            echo $output;
            cli()->primary('Backfilled group '.$groupName);
        }
    }

    // Parallelize across groups only. A later successful range must never
    // checkpoint past a failed range belonging to the same worker.
    private function runGroupWindows(bool $safe, int $limit = 0): void
    {
        $settings = app(ConfigurationProvider::class)->ingestion();
        $threads = max(1, (int) $settings->backfillThreads);
        $configuredThreads = $threads;
        if (config('nntmux.german_video_only') && getenv('NNTMUX_DE_FAST') === '1') {
            $server = config('nntmux_nntp.use_alternate_nntp_server') ? 'alternate' : 'main';
            $threads = GroupYield::workerPlan(
                (int) $settings->binaryThreads, $configuredThreads, (int) config("nntmux_nntp.{$server}_nntp_connections")
            )['backfill'];
        }
        $quantity = $limit > 0 ? $limit : max(1, (int) $settings->backfillQuantity);
        $eligible = DB::table('usenet_groups')->where('active', 1)->where('backfill', 1)
            ->where('first_record', '>', 0)->where('backfill_target', '>', 0)
            ->whereRaw('(first_record_postdate IS NULL OR first_record_postdate > NOW() - INTERVAL backfill_target DAY)');
        if ($safe && (int) $settings->backfillDaysMode === 2) {
            $eligible->where('first_record_postdate', '>', Carbon::parse($settings->safeBackfillDate));
        }
        $names = $eligible->orderByDesc('first_record_postdate')->orderBy('id')->pluck('name')->all();
        if (config('nntmux.german_video_only')) {
            $names = \App\Services\Yenc\GroupYield::prioritize($names);
        }
        // Concurrency changes scheduling only, never the requested article budget.
        $budget = $quantity * ($safe ? $configuredThreads : count($names));
        $commands = [];
        foreach (GroupBackfillWindow::distribute($names, $budget) as $name => $amount) {
            $commands[$name] = $safe
                ? [PHP_BINARY, base_path('artisan'), 'backfill:group', $name, '2', (string) $amount]
                : [PHP_BINARY, base_path('artisan'), 'update:backfill', $name, (string) $amount];
        }
        if (! $commands) {
            $this->headerNone();

            return;
        }
        if (config('nntmux.stream_fork_output', false)) {
            $this->runStreamingCommands(array_values($commands), $threads, 'backfill');

            return;
        }
        $this->headerStart('backfill', count($commands), $threads);
        foreach ($this->runParallelCommands($commands, $threads) as $output) {
            echo $output;
        }
    }
}
