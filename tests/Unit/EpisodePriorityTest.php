<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Binaries\EpisodePriority;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\TestCase;

final class EpisodePriorityTest extends TestCase
{
    private mixed $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Cache::getFacadeRoot();
        Cache::swap(new Repository(new ArrayStore));
    }

    protected function tearDown(): void
    {
        Cache::swap($this->previous);
        parent::tearDown();
    }

    public function test_waiter_reserves_only_its_group_and_releases_after_handoff(): void
    {
        $free = static fn () => true;
        $never = static fn () => self::fail('Unexpected wait');
        self::assertTrue(EpisodePriority::acquire('a', true, static fn () => false, static function ($seconds) use ($free, $never) {
            self::assertSame(20, $seconds);
            self::assertTrue(EpisodePriority::waiting('A'));
            self::assertFalse(EpisodePriority::acquire('a', false, $free, $never));
            self::assertTrue(EpisodePriority::acquire('b', false, $free, $never));
            self::assertFalse(EpisodePriority::acquire('a', true, static fn () => false, $never));
            self::assertTrue(EpisodePriority::waiting('a'));

            return true;
        }));
        self::assertFalse(EpisodePriority::waiting('a'));
        self::assertTrue(EpisodePriority::acquire('a', false, $free, $never));
    }

    public function test_timeout_does_not_claim_success_or_leave_a_reservation(): void
    {
        self::assertFalse(EpisodePriority::acquire('a', true, static fn () => false,
            static fn () => throw new LockTimeoutException));
        self::assertFalse(EpisodePriority::waiting('a'));
    }

    public function test_uncontended_scan_does_not_wait(): void
    {
        self::assertTrue(EpisodePriority::acquire('a', true, static fn () => true,
            static fn () => self::fail('Unexpected wait')));
    }

    public function test_laravel_lock_handoff_keeps_exclusive_ownership(): void
    {
        $store = new ArrayStore;
        $backfill = $store->lock('scan:a', 60);
        $episode = $store->lock('scan:a', 60);
        self::assertTrue($backfill->get());
        self::assertTrue(EpisodePriority::acquire('a', true, $episode->get(...),
            static function ($seconds) use ($backfill, $episode) {
                self::assertTrue(EpisodePriority::waiting('a'));
                self::assertFalse($episode->get());
                self::assertTrue($backfill->release());

                return $episode->block($seconds);
            }));
        self::assertFalse($backfill->get());
        self::assertTrue($episode->release());
        self::assertTrue(EpisodePriority::acquire('a', false, $backfill->get(...), $backfill->block(...)));
        self::assertTrue($backfill->release());
    }
}
