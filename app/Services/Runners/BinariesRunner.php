<?php

declare(strict_types=1);

namespace App\Services\Runners;

use App\Services\Binaries\WantedHistory;
use App\Services\Configuration\ConfigurationProvider;
use Illuminate\Support\Facades\DB;

class BinariesRunner extends BaseRunner
{
    public function binaries(int $maxPerGroup): void
    {
        $work = DB::select(
            sprintf(
                'SELECT name, %d AS max FROM usenet_groups WHERE active = 1',
                $maxPerGroup
            )
        );
        if (config('nntmux.german_video_only')) {
            $work = \App\Services\Yenc\GroupYield::prioritize($work);
        }

        $maxProcesses = $this->headerConcurrency();

        $count = count($work);
        if ($count === 0) {
            $this->headerNone();

            return;
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($work as $group) {
                $commands[] = [PHP_BINARY, base_path('artisan'), 'update:binaries', (string) $group->name, (string) $group->max];
            }
            $this->runStreamingCommands(WantedHistory::jobs($maxProcesses) + $commands, $maxProcesses, 'binaries');

            return;
        }

        $this->headerStart('binaries', $count, $maxProcesses);

        // Build commands array for parallel execution
        $commands = [];
        foreach ($work as $group) {
            $commands[$group->name] = [PHP_BINARY, base_path('artisan'), 'update:binaries', (string) $group->name, (string) $group->max];
        }

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands(WantedHistory::jobs($maxProcesses) + $commands, $maxProcesses);

        foreach ($results as $groupName => $output) {
            echo $output;
            if (!str_starts_with((string) $groupName, 'wanted:')) {
                cli()->primary('Updated group '.$groupName);
            }
        }
    }

    private function headerConcurrency(): int
    {
        $settings = app(ConfigurationProvider::class)->ingestion();
        if (! config('nntmux.german_video_only') || getenv('NNTMUX_DE_FAST') !== '1') {
            return (int) $settings->binaryThreads;
        }
        $server = config('nntmux_nntp.use_alternate_nntp_server') ? 'alternate' : 'main';

        return \App\Services\Yenc\GroupYield::headerWorkers(
            (int) $settings->binaryThreads, (int) $settings->backfillThreads, (int) config("nntmux_nntp.{$server}_nntp_connections")
        );
    }

    public function safeBinaries(): void
    {
        // update group stats - Updated to use new script location (modernized)
        $this->executeCommand([PHP_BINARY, base_path('artisan'), 'groups:update']);

        $maxHeaders = (int) app(ConfigurationProvider::class)->ingestion()->maxHeadersPerIteration ?: 1000000;
        $maxMessages = (int) app(ConfigurationProvider::class)->ingestion()->maxMessages;

        // Prevent division by zero - ensure maxmssgs is at least 1
        if ($maxMessages < 1) {
            $defaultMaxMessages = 20000;
            cli()->warning('maxmssgs setting is invalid or not set, using default of '.$defaultMaxMessages);
            $maxMessages = $defaultMaxMessages;
        }

        $maxProcesses = $this->headerConcurrency();

        $groups = DB::select(
            '
            SELECT g.name AS groupname, g.last_record AS our_last,
                a.last_record AS their_last
            FROM usenet_groups g
            INNER JOIN short_groups a ON g.active = 1 AND g.name = a.name
            ORDER BY a.last_record DESC'
        );
        if (config('nntmux.german_video_only')) {
            $groups = \App\Services\Yenc\GroupYield::prioritize($groups);
        }

        if (empty($groups)) {
            $this->headerNone();

            return;
        }

        $i = 1;
        $queues = [];
        $owners = [];
        foreach ($groups as $group) {
            $firstJob = $i;
            if ((int) $group->our_last === 0) {
                $queues[$i] = sprintf('update_group_headers  %s', $group->groupname);
                $i++;
            } else {
                $count = $group->their_last - $group->our_last - 20000; // skip first 20k
                if ($count <= $maxMessages * 2) {
                    $queues[$i] = sprintf('update_group_headers  %s', $group->groupname);
                    $i++;
                } else {
                    $after = \App\Services\Binaries\WantedQueue::enabled();
                    if (!$after) {
                        $queues[$i++] = sprintf('part_repair  %s', $group->groupname);
                    }
                    $getEach = (int) floor(min($count, $maxHeaders) / $maxMessages);
                    $remaining = (int) (min($count, $maxHeaders) - $getEach * $maxMessages);
                    for ($j = 0; $j < $getEach; $j++) {
                        $queues[$i] = sprintf('get_range  binaries  %s  %s  %s  %s', $group->groupname, $group->our_last + $j * $maxMessages + 1, $group->our_last + $j * $maxMessages + $maxMessages, $i);
                        $i++;
                    }
                    if ($remaining > 0) {
                        $start = $group->our_last + $getEach * $maxMessages + 1;
                        $end = $start + $remaining - 1;
                        $queues[$i] = sprintf('get_range  binaries  %s  %s  %s  %s', $group->groupname, $start, $end, $i);
                        $i++;
                    }
                    if ($after) {
                        $queues[$i++] = sprintf('part_repair  %s', $group->groupname);
                    }
                }
            }
            for ($id = $firstJob; $id < $i; $id++) {
                $owners[$id] = $group->groupname;
            }
        }
        if (config('nntmux.german_video_only')) {
            $queues = \App\Services\Yenc\GroupYield::interleave($queues, $owners);
        }

        // Streaming mode
        if ((bool) config('nntmux.stream_fork_output', false) === true) {
            $commands = [];
            foreach ($queues as $queue) {
                $commands[] = $this->buildDnrCommand($queue);
            }
            $this->runStreamingCommands(WantedHistory::jobs($maxProcesses) + $commands, $maxProcesses, 'safe_binaries');

            return;
        }

        $this->headerStart('safe_binaries', count($queues), $maxProcesses);

        // Build commands array with group info for parallel execution
        $commands = [];
        $groupMapping = [];
        foreach ($queues as $idx => $queue) {
            preg_match('/alt\..+/i', $queue, $hit);
            $commands[$idx] = $this->buildDnrCommand($queue);
            $groupMapping[$idx] = $hit[0] ?? '';
        }

        // Process using parallel commands with configurable timeout
        $results = $this->runParallelCommands(WantedHistory::jobs($maxProcesses) + $commands, $maxProcesses);

        foreach ($results as $idx => $output) {
            if (is_string($idx) && str_starts_with($idx, 'wanted:')) {
                echo $output;
                continue;
            }
            $group = $groupMapping[$idx] ?? '';
            if (! empty($group)) {
                echo $output;
                cli()->primary('Updated group '.$group);
            }
        }
    }
}
