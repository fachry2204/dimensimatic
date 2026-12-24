<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CollectPendingSoundfreshReleases;
use App\Jobs\QueueSoundOnStatusChecks;
use App\Jobs\QueueAutomaticPublishReleases;
use App\Models\AutomationRun;
use App\Models\AutomationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class AutomaticRunCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_cycle_collects_then_submits_under_review_then_checks_status(): void
    {
        Queue::fake();
        $this->travelTo(now()->setTime(9, 0));
        AutomationSetting::create([
            'automatic_run_enabled' => true,
            'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '08:00',
            'automatic_run_end_time' => '22:00',
            'automatic_run_last_started_at' => now()->subMinutes(31),
        ]);

        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);

        Queue::assertPushed(CollectPendingSoundfreshReleases::class, 1);
        Queue::assertNotPushed(QueueAutomaticPublishReleases::class);
        $this->assertNotNull(AutomationSetting::current()->automatic_run_last_started_at);

        // The collection is still running: nothing else may start.
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertNotPushed(QueueAutomaticPublishReleases::class);

        // A duplicate or failed release leaves the run "running" without any job; the cycle still continues.
        AutomationRun::query()->update(['status' => 'running']);
        $this->travel(3)->minutes();
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertPushed(QueueAutomaticPublishReleases::class, 1);
        Queue::assertNotPushed(QueueSoundOnStatusChecks::class);

        $this->travel(3)->minutes();
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertPushed(QueueSoundOnStatusChecks::class, fn (QueueSoundOnStatusChecks $job): bool => $job->sourceTab === 'uploading');

        // Finished: the next cycle waits for the interval, then starts by itself.
        $this->travel(3)->minutes();
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertPushed(CollectPendingSoundfreshReleases::class, 1);
        $this->travel(25)->minutes();
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertPushed(CollectPendingSoundfreshReleases::class, 2);
    }

    public function test_stopped_cycle_does_not_continue_to_submit(): void
    {
        Queue::fake();
        AutomationSetting::create(['automatic_run_enabled' => true, 'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '00:00', 'automatic_run_end_time' => '00:00']);
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        AutomationRun::query()->update(['status' => 'stopped']);
        $this->travel(3)->minutes();
        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);
        Queue::assertNotPushed(QueueAutomaticPublishReleases::class);
    }

    public function test_app_start_clears_old_schedule_locks_and_resumes_the_schedule_after_an_update(): void
    {
        $this->artisan('list');
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $this->assertFalse($events->first(fn ($event) => str_contains((string) $event->command, 'dimensimatic:auto-run'))->withoutOverlapping);
        $health = $events->first(fn ($event) => str_contains((string) $event->command, 'soundon:session:health'));
        $health->mutex->create($health);
        AutomationSetting::current()->update(['automatic_run_enabled' => false]);
        \Illuminate\Support\Facades\Cache::forever(\App\Actions\Automation\StopWorkForUpdate::RESUME_KEY, true);
        $this->artisan('automation:clear-working-data')->assertSuccessful();
        $this->assertFalse($health->mutex->exists($health));
        $this->assertTrue(AutomationSetting::current()->automatic_run_enabled);
        // Only once: a schedule the operator turns off later stays off.
        AutomationSetting::current()->update(['automatic_run_enabled' => false]);
        $this->artisan('automation:clear-working-data')->assertSuccessful();
        $this->assertFalse(AutomationSetting::current()->automatic_run_enabled);
    }

    public function test_automatic_run_skips_outside_active_hours(): void
    {
        Queue::fake();
        $this->travelTo(now()->setTime(23, 0));
        AutomationSetting::create([
            'automatic_run_enabled' => true,
            'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '08:00',
            'automatic_run_end_time' => '22:00',
            'automatic_run_last_started_at' => now()->subMinutes(31),
        ]);

        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_automatic_run_respects_interval(): void
    {
        Queue::fake();
        $this->travelTo(now()->setTime(9, 0));
        AutomationSetting::create([
            'automatic_run_enabled' => true,
            'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '08:00',
            'automatic_run_end_time' => '22:00',
            'automatic_run_last_started_at' => now()->subMinutes(10),
        ]);

        $this->artisan('dimensimatic:auto-run')->assertExitCode(0);

        Queue::assertNothingPushed();
    }

    public function test_running_publish_or_cms_queue_prevents_another_automatic_cycle(): void
    {
        Queue::fake();
        $this->travelTo(now()->setTime(9, 0));
        AutomationSetting::create(['automatic_run_enabled' => true, 'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '00:00', 'automatic_run_end_time' => '00:00']);
        $item = \App\Models\PublishRelease::create(['draft_id' => 'busy', 'draft_url' => 'https://example.test/draft',
            'title' => 'Busy Track', 'artist' => 'QA', 'status' => 'updating_cms']);
        $this->artisan('dimensimatic:auto-run')->assertSuccessful();
        Queue::assertNothingPushed();
        $item->update(['status' => 'success']);
        \Illuminate\Support\Facades\DB::table('jobs')->insert(['queue' => 'cms-verification', 'payload' => '{}',
            'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        $this->artisan('dimensimatic:auto-run')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_disabled_or_concurrent_cycle_does_not_enqueue_work(): void
    {
        Queue::fake();
        $this->artisan('dimensimatic:auto-run')->assertSuccessful();
        Queue::assertNothingPushed();
        AutomationSetting::current()->update(['automatic_run_enabled' => true,
            'automatic_run_start_time' => '00:00', 'automatic_run_end_time' => '00:00']);
        $lock = \Illuminate\Support\Facades\Cache::lock('automation:automatic-cycle', 120);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('dimensimatic:auto-run')->assertSuccessful();
            Queue::assertNothingPushed();
        } finally { $lock->release(); }
    }

    public function test_working_hours_use_local_release_timezone(): void
    {
        Queue::fake();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 16:00:00', 'UTC'));
        AutomationSetting::create(['automatic_run_enabled' => true, 'automatic_run_interval_minutes' => 30,
            'automatic_run_start_time' => '08:00', 'automatic_run_end_time' => '22:00']);
        $this->artisan('dimensimatic:auto-run')->assertSuccessful();
        Queue::assertNothingPushed();
    }
}
