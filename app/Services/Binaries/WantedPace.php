<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use Illuminate\Support\Facades\Cache;

final class WantedPace
{
    public const IDLE = 8;
    public const DEADLINE = 15;
    public const SLICE = 20;

    public static function enabled(): bool
    {
        return getenv('NNTMUX_DE_PACE') === '1';
    }

    public static function state(string $group): array
    {
        return Cache::get('de:wanted:pace:'.$group, []);
    }

    /** Requests are 4000, 2000, 1000 or 500 numbers. A paired 4000 request
     * is still checkpointed in two separate blocks of 2000. */
    public static function width(array $state): int
    {
        return 4000 >> min(3, max(0, (int) ($state['level'] ?? 0)));
    }

    public static function advance(array $previous, int $peakMs, bool $failed, int $now): array
    {
        $level = min(3, max(0, (int) ($previous['level'] ?? 0)));
        $streak = 0;
        $failures = 0;
        $pause = 0;
        if ($failed) {
            $level = 3;
            $failures = min(4, ($previous['failures'] ?? 0) + 1);
            $pause = $now + min(300, 45 << ($failures - 1));
        } elseif ($peakMs >= 6000) {
            $level = min(3, $level + 1);
        } elseif ($peakMs > 0 && $peakMs <= 2000 && $level > 0) {
            $streak = ($previous['streak'] ?? 0) + 1;
            if ($streak >= 2) {
                $level--;
                $streak = 0;
            }
        }
        return compact('level', 'streak', 'failures', 'pause');
    }

    public static function record(string $group, array $state, int $peakMs, bool $failed): void
    {
        Cache::put('de:wanted:pace:'.$group, self::advance($state, $peakMs, $failed, time()), 21600);
    }

    /** Keep fast groups first. Use a second idle slot for a slow group when available. */
    public static function select(array $names, array $states, array $busy, int $slots, int $turn, int $slowTurn, int $now): array
    {
        $fast = $slow = [];
        foreach ($names as $name) {
            if (($states[$name]['pause'] ?? 0) > $now || in_array($name, $busy, true)) {
                continue;
            }
            if (($states[$name]['level'] ?? 0) > 0) {
                $slow[] = $name;
            } else {
                $fast[] = $name;
            }
        }
        $occupied = array_filter($busy, static fn ($g) => ($states[$g]['level'] ?? 0) > 0);
        $reserve = !$occupied && $slow && $slots > 0 && ($slots > 1 || !$fast || ($turn % 3 === 2));
        $normal = WantedHistory::rotate($fast, $turn, $slots - (int) $reserve);
        $available = $reserve ? min(2, $slots - count($normal)) : (int) (!$fast && $slots > 0 && count($occupied) === 1);
        $probe = WantedHistory::rotate($slow, $slowTurn, $available);
        return [[...$normal, ...$probe], $turn + max(1, count($normal)), $slowTurn + count($probe)];
    }

    /** Only wrap NNTP calls in the dedicated command process. Never interrupt
     * parsing, DB commits or cursor updates. Preserve existing alarm users. */
    public static function network(callable $operation): mixed
    {
        if (!function_exists('pcntl_alarm') || !function_exists('pcntl_async_signals')
            || !function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_signal')
            || pcntl_signal_get_handler(SIGALRM) !== SIG_DFL) {
            return $operation();
        }
        $async = pcntl_async_signals(true);
        try {
            pcntl_signal(SIGALRM, static function (): void {
                throw new \RuntimeException('NNTP overview deadline');
            }, false);
            pcntl_alarm(self::DEADLINE);
            return $operation();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
    }
}
