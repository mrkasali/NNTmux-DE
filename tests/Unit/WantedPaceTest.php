<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\WantedPace;
use PHPUnit\Framework\TestCase;

final class WantedPaceTest extends TestCase
{
    public function test_defer_and_recover(): void
    {
        $state = [];
        self::assertSame(4000, WantedPace::width($state));
        foreach ([45, 90, 180, 300, 300] as $delay) {
            $state = WantedPace::advance($state, 15000, true, 1000);
            self::assertSame(500, WantedPace::width($state));
            self::assertSame(1000 + $delay, $state['pause']);
        }
        foreach ([500, 1000, 1000, 2000, 2000, 4000] as $expected) {
            $state = WantedPace::advance($state, 900, false, 2000);
            self::assertSame($expected, WantedPace::width($state));
            self::assertSame(0, $state['pause']);
        }
        self::assertSame(2000, WantedPace::width(WantedPace::advance($state, 6800, false, 2100)));
    }

    public function test_slow_groups_do_not_block_fast_groups(): void
    {
        $names = ['a','b','c','d','e','f'];
        $states = ['a'=>['level'=>1], 'b'=>['level'=>3], 'c'=>['pause'=>300]];
        [$selected, $turn, $probe] = WantedPace::select($names, $states, [], 4, 0, 0, 50);
        self::assertSame(['d','e','f','a'], $selected);
        self::assertSame(['d','e','f','b'], WantedPace::select($names, $states, [], 4, $turn, $probe, 100)[0]);
        self::assertSame(['e','f'], WantedPace::select($names, $states, ['d','b'], 3, 0, 0, 60)[0]);
        self::assertSame(['a'], WantedPace::select($names, $states, [], 1, 2, 0, 60)[0]);
        self::assertSame(['c'], WantedPace::select($names, $states, [], 1, 0, 0, 300)[0]);
        self::assertSame([], WantedPace::select($names, $states, [], 0, 0, 0, 300)[0]);
    }

    public function test_spare_capacity_can_probe_two_slow_groups_but_never_a_paused_one(): void
    {
        $states = ['a'=>['level'=>3], 'b'=>['level'=>2], 'c'=>['pause'=>400], 'd'=>['level'=>1]];
        $names = array_keys($states);
        self::assertSame(['a','b'], WantedPace::select($names, $states, [], 3, 0, 0, 10)[0]);
        self::assertSame(['b'], WantedPace::select($names, $states, ['a'], 2, 0, 0, 10)[0]);
        self::assertSame([], WantedPace::select($names, $states, ['a','b'], 2, 0, 0, 10)[0]);
        self::assertSame(['e','a','b'], WantedPace::select([...$names,'e'], $states, [], 3, 0, 0, 10)[0]);
    }

    public function test_network_guard_preserves_result_and_exception(): void
    {
        self::assertSame(17, WantedPace::network(static fn () => 17));
        $this->expectException(\RuntimeException::class);
        WantedPace::network(static fn () => throw new \RuntimeException('timeout'));
    }
}
