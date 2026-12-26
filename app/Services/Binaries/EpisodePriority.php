<?php

declare(strict_types=1);

namespace App\Services\Binaries;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

final class EpisodePriority
{
    public const LEASE = 120;

    /** Never continue a scan after another worker has taken ownership. */
    public static function renew(\Illuminate\Cache\Lock ...$locks): void
    {
        foreach ($locks as $lock) {
            if (! $lock->refresh(self::LEASE)) {
                throw new \RuntimeException('Group lease lost');
            }
        }
    }

    public static function key(string $group): string
    {
        return 'de:gaps:waiting:'.strtolower($group);
    }

    public static function waiting(string $group): bool
    {
        return Cache::has(self::key($group));
    }

    /** A reservation only requests a handoff. The original lock still owns the scan. */
    public static function acquire(string $group, bool $episode, callable $attempt, callable $wait): bool
    {
        if (! $episode) {
            return ! self::waiting($group) && $attempt();
        }
        if ($attempt()) {
            return true;
        }
        $key = self::key($group);
        if (! Cache::add($key, 1, 45)) {
            return false;
        }
        try {
            return $wait(WantedPace::DEADLINE + 5);
        } catch (LockTimeoutException) {
            return false;
        } finally {
            Cache::forget($key);
        }
    }
}
