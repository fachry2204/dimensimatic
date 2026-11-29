<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CollectPendingSoundfreshReleases;
use App\Jobs\QueueSoundOnStatusChecks;
use App\Jobs\QueueAutomaticPublishReleases;
use App\Models\AutomationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class AutomaticRunCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_run_queues_release_collection_and_status_check_when_due(): void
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

        Queue::assertPushed(CollectPendingSoundfreshReleases::class);
        Queue::assertPushed(QueueSoundOnStatusChecks::class, fn (QueueSoundOnStatusChecks $job): bool => $job->sourceTab === 'uploading');
        Queue::assertPushed(QueueAutomaticPublishReleases::class);
        $this->assertNotNull(AutomationSetting::current()->automatic_run_last_started_at);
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
