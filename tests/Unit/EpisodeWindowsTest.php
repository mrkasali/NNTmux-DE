<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\EpisodeWindows;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\TestCase;

final class EpisodeWindowsTest extends TestCase
{
    public function test_parallel_rotation_covers_every_window_in_each_group(): void
    {
        $expected = [[0, 7], [7, 30], [30, 60], [60, 90]];
        foreach (range(0, 3) as $i) {
            $groups = $times = [];
            foreach (range(0, 3) as $j) {
                $groups[] = EpisodeWindows::window($i, 123456 + $j);
                $times[] = EpisodeWindows::window($j, 123456 + $i);
            }
            sort($groups);
            sort($times);
            self::assertSame($expected, $groups);
            self::assertSame($expected, $times);
        }
    }

    public function test_empty_and_interrupted_probes_do_not_move_the_bracket(): void
    {
        $state = [];
        $epoch = 1700000000;
        $last = 10000000;
        $target = $epoch - 2456789;
        self::assertNull(EpisodeWindows::locate(1, $last, $target, $state, static fn () => []));
        self::assertArrayNotHasKey('low', $state);
        $read = static fn ($a) => [['Number' => $a, 'Date' => $epoch - $last + $a]];
        $calls = 0;
        $pause = static function ($a) use (&$calls, $read) {
            return ++$calls === 2 ? null : $read($a);
        };
        self::assertNull(EpisodeWindows::locate(1, $last, $target, $state, $pause));
        self::assertGreaterThan(1, $state['low']);
        $split = EpisodeWindows::locate(1, $last, $target, $state, $read);
        self::assertEqualsWithDelta($last - 2456789, $split, 1000);
    }

    public function test_shared_boundaries_partition_large_article_ranges_without_gaps(): void
    {
        $before = Cache::getFacadeRoot();
        Cache::swap(new Repository(new ArrayStore));
        try {
            $epoch = 1700000000;
            $last = 10000000000;
            $first = $last - 100 * 86400 * 100;
            $fetch = static function ($a, $b) use ($epoch, $last) {
                self::assertSame(16, $b - $a + 1);
                $date = $epoch - intdiv($last - $a, 100);

                return [['Number' => $a, 'Date' => $date], ['Number' => $b, 'Date' => $date],
                    ['Number' => $a + 1, 'Date' => 100]];
            };
            $next = $first;
            foreach ([3, 2, 1, 0] as $i) {
                $window = EpisodeWindows::window($i, 0);
                [$lo, $hi] = EpisodeWindows::bounds('test', $epoch, $window, $first, $last, $fetch);
                self::assertSame($next, $lo);
                self::assertEqualsWithDelta($last - $window[0] * 86400 * 100, $hi, 1200);
                $next = $hi + 1;
                self::assertSame([$lo, $hi], EpisodeWindows::bounds('test', $epoch, $window,
                    $first, $last, static fn () => self::fail('Unexpected probe')));
            }
            self::assertSame($last + 1, $next);
            self::assertLessThanOrEqual(500, EpisodeWindows::PROBES * EpisodeWindows::SAMPLE);
        } finally {
            Cache::swap($before);
        }
    }
}
