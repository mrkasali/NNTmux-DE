<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminDashboardAutoRefreshTest extends TestCase
{
    public static function monitorPeriods(): array
    {
        return [
            'default' => [null, 24],
            'short' => ['6', 6],
            'week' => ['168', 168],
            'unsupported' => ['48', 24],
        ];
    }

    #[DataProvider('monitorPeriods')]
    public function test_index_monitor_preserves_the_selected_period_and_escapes_release_titles(?string $period, int $hours): void
    {
        if ($period !== null) {
            request()->query->set('zeit', $period);
        }

        $now = 1700000000;
        $title = '<script>alert(1)</script>';
        $bins = $hours === 168 ? 14 : 12;
        cache()->put('de:monitor:v1069:'.$hours, [
            'now' => $now, 'from' => $now - $hours * 3600, 'step' => intdiv($hours * 3600, $bins),
            'bins' => array_fill(0, $bins, [0, 0]), 'groups' => [], 'movies' => 0, 'tv' => 0,
            'summary' => (object) ['stock' => 1, 'movies' => 1, 'tv' => 0, 'bytes' => 42, 'shows_count' => 0, 'linked' => 0],
            'news' => [(object) ['searchname' => $title, 'categories_id' => 2040, 'adddate' => '2023-10-01 10:00:00', 'size' => 42]],
            'active' => 1, 'backfill' => 1, 'strict' => true, 'pending' => 0, 'failed' => 0,
            'limit' => 64 * 1024 * 1024, 'stamp' => 0, 'missing' => null, 'shows' => null,
            'runs' => [], 'hdr' => 0, 'done' => 0, 'errs' => 0, 'reused' => 0, 'peak' => 0,
            'timeouts' => 0, 'links' => 0, 'linkErr' => 0, 'ln' => 0, 'archives' => [],
        ], 60);

        $html = view('admin.dashboard', ['dashboard' => [], 'grafanaPanels' => []])->render();

        $this->assertStringContainsString('<h1>Indexmonitor</h1>', $html);
        $this->assertStringContainsString('?ansicht=system', $html);
        $this->assertStringContainsString('?zeit='.$hours.'" class="de-btn" id="nm-reload"', $html);
        $this->assertSame($bins, substr_count($html, 'class="de-col"'));
        $this->assertStringContainsString('64 MiB', $html);
        $this->assertStringContainsString(e($title), $html);
        $this->assertStringNotContainsString($title, $html);
        $this->assertStringNotContainsString('x-data="adminDashboard"', $html);
    }

    public function test_system_dashboard_embeds_an_escaped_snapshot_and_keeps_refresh_targets_for_empty_payments(): void
    {
        request()->query->set('ansicht', 'system');
        $dashboard = [
            'generated_at_time' => '12:30:00',
            'registrationStatus' => ['effective_status_label' => 'Invite', 'manual_status_label' => 'Closed', 'message' => 'Invitation only'],
            'stats' => [
                'releases' => 12534982, 'releases_today' => 1, 'users' => 50, 'users_today' => 2,
                'groups' => 24, 'active_groups' => 20, 'failed' => 4, 'reported' => 3,
                'soft_deleted_users' => 4, 'permanently_deleted_users' => 7,
            ],
            'recent_activity' => [['message' => '</script><script>alert(1)</script>']],
            'recent_payments' => [],
        ];
        $html = view('admin.dashboard', ['dashboard' => $dashboard, 'grafanaPanels' => []])->render();
        $this->assertStringContainsString('x-data="adminDashboard"', $html);
        $this->assertStringContainsString(route('admin.api.dashboard-data'), $html);
        $this->assertStringContainsString('12,534,982', $html);
        $this->assertStringContainsString('12:30:00', $html);
        $this->assertStringContainsString('Health every minute · Statistics every 15 min', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertSame(1, preg_match('~data-snapshot>(.*?)</script>~s', $html, $matches));
        $this->assertSame($dashboard, json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('x-show="payments.length"', $html);
        $this->assertStringContainsString('revenue.revenue_year', $html);
        $this->assertStringContainsString('revenue.revenue_30d', $html);
        $this->assertStringContainsString('data-chart="cpu"', $html);
        $this->assertStringContainsString('data-chart="ram"', $html);
        $this->assertStringContainsString('data-chart="downloads"', $html);
        $this->assertStringContainsString('data-chart="api_hits"', $html);

        $grafana = view('admin.dashboard', [
            'dashboard' => $dashboard,
            'grafanaPanels' => [['title' => 'CPU', 'url' => '/grafana/panel']],
        ])->render();
        $this->assertStringContainsString('x-data="grafanaPanels"', $grafana);
        $this->assertStringNotContainsString('data-chart="cpu"', $grafana);
        $this->assertStringNotContainsString('data-chart="ram"', $grafana);
        $this->assertStringContainsString('data-chart="downloads"', $grafana);
    }

    public function test_dashboard_warmer_runs_every_fifteen_minutes_without_overlapping(): void
    {
        $events = app(Schedule::class)->events();
        $warmer = collect($events)->first(
            static fn ($event): bool => str_contains($event->command ?? '', 'admin:warm-dashboard')
        );

        $this->assertNotNull($warmer);
        $this->assertSame('*/15 * * * *', $warmer->expression);
        $this->assertTrue($warmer->withoutOverlapping);
    }
}
