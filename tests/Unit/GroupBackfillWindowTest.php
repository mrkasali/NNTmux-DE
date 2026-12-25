<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Backfill\GroupBackfillWindow;
use PHPUnit\Framework\TestCase;

final class GroupBackfillWindowTest extends TestCase
{
    public function test_stop_at_group_day_limit_in_article_mode(): void
    {
        $now = strtotime('2026-12-25 19:10:00 UTC');
        self::assertFalse(GroupBackfillWindow::needsHistory(7, '2026-11-05 18:14:55 UTC', $now));
        self::assertTrue(GroupBackfillWindow::needsHistory(7, '2026-12-25 08:30:09 UTC', $now));
        self::assertFalse(GroupBackfillWindow::needsHistory(7, $now - 604800, $now));
        self::assertTrue(GroupBackfillWindow::needsHistory(7, $now - 604799, $now));
        self::assertFalse(GroupBackfillWindow::needsHistory(0, null, $now));
        self::assertTrue(GroupBackfillWindow::needsHistory(7, null, $now));
    }

    public function test_shared_budget_is_bounded_and_preserves_priority(): void
    {
        $names = ['tv', 'movies', 'other'];
        self::assertSame(['tv' => 4, 'movies' => 3, 'other' => 3], GroupBackfillWindow::distribute($names, 10));
        self::assertSame(['tv' => 1], GroupBackfillWindow::distribute($names, 1));
        self::assertSame([], GroupBackfillWindow::distribute([], 500));
        self::assertSame([], GroupBackfillWindow::distribute($names, 0));
        self::assertSame(20000, array_sum(GroupBackfillWindow::distribute($names, 20000)));
    }
}
