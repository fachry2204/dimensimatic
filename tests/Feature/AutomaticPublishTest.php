<?php

namespace Tests\Feature;

use App\Jobs\{PublishSoundOnRelease, QueueAutomaticPublishReleases};
use App\Livewire\Automation\SoundOnReviews;
use App\Models\{AutomationAccount, AutomationRun, PublishRelease, User};
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Http, Queue};
use Livewire\Livewire;
use Tests\TestCase;

class AutomaticPublishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        foreach (['soundon', 'soundfresh'] as $platform) AutomationAccount::create([
            'platform' => $platform, 'name' => $platform, 'status' => 'active',
            'session_state_encrypted' => ['cookies' => []], 'last_authenticated_at' => now(),
        ]);
    }

    private function release(string $key, string $title = 'QA Track'): array
    {
        return ['release_id' => $key, 'title' => $title, 'primary_artist' => 'QA Artist',
            'detail_url' => 'https://dimensisuara.id/admin/releases/'.$key];
    }

    private function fakeWorker(array $items): void
    {
        Http::fake([
            '*/v1/runtime' => Http::response(['data' => ['version' => config('automation.bundled_app_version'), 'capabilities' => ['publish-reconcile']]]),
            '*/v1/soundfresh/pending' => Http::response(['data' => ['items' => $items]]),
            '*/drafts/publish' => Http::response(['data' => ['published' => true]]),
            '*' => Http::response(['data' => ['status' => 'uploading']]),
        ]);
    }

    private function automaticRun(): AutomationRun
    {
        return AutomationRun::create(['status' => 'completed', 'summary_json' => ['automatic_run' => true]]);
    }

    public function test_automatic_collection_queues_publish_and_existing_handler_confirms_cms(): void
    {
        $run = $this->automaticRun();
        $this->fakeWorker([$this->release('new')]);
        $collector = new QueueAutomaticPublishReleases($run->id);
        app()->call([$collector, 'handle']);
        $item = PublishRelease::firstOrFail();
        Queue::assertPushed(PublishSoundOnRelease::class, fn ($job) => $job->publishReleaseId === $item->id);
        $this->assertSame('queued', $item->status);
        app()->call([new PublishSoundOnRelease($item->id), 'handle']);
        $this->assertSame('success', $item->fresh()->status);
        $this->assertNotNull($item->fresh()->cms_uploaded_at);
        $this->assertNotNull($item->fresh()->soundon_published_at);
        app()->call([$collector, 'handle']);
        Queue::assertPushed(PublishSoundOnRelease::class, 1);
        $this->assertCount(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/v1/soundfresh/pending')));
    }

    public function test_automatic_publish_skips_previous_success_failure_and_ambiguous_metadata(): void
    {
        foreach (['success', 'failed', 'publishing'] as $status) PublishRelease::create([
            'draft_id' => $status, 'draft_url' => 'https://www.soundon.global/library/list', 'title' => $status,
            'artist' => 'QA Artist', 'cms_release_id' => $status, 'cms_release_url' => $this->release($status)['detail_url'], 'status' => $status,
        ]);
        $this->fakeWorker([
            $this->release('success', 'success'), $this->release('failed', 'failed'), $this->release('publishing', 'publishing'),
            $this->release('duplicate-a'), $this->release('duplicate-b'), $this->release('eligible', 'Unique Track'),
        ]);
        $run = $this->automaticRun();
        app()->call([new QueueAutomaticPublishReleases($run->id), 'handle']);
        Queue::assertPushed(PublishSoundOnRelease::class, 1);
        $this->assertDatabaseHas('publish_releases', ['cms_release_id' => 'failed', 'status' => 'failed']);
        $this->assertDatabaseHas('publish_releases', ['cms_release_id' => 'duplicate-a', 'status' => 'blocked']);
        $this->assertSame(5, $run->fresh()->summary_json['automatic_publish_skipped']);
    }

    public function test_stopped_run_does_not_read_or_publish_remote_releases(): void
    {
        Http::fake();
        $run = $this->automaticRun();
        $run->update(['status' => 'stopped', 'stop_requested_at' => now()]);
        app()->call([new QueueAutomaticPublishReleases($run->id), 'handle']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_stop_during_collection_prevents_publish_from_being_queued(): void
    {
        $run = $this->automaticRun();
        Http::fake(function () use ($run) {
            $run->update(['status' => 'stopped', 'stop_requested_at' => now()]);
            return Http::response(['data' => ['items' => [$this->release('stopped-during-fetch')]]]);
        });
        app()->call([new QueueAutomaticPublishReleases($run->id), 'handle']);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('publish_releases', 0);
    }

    public function test_collection_failure_is_recorded_and_visible_without_marking_publish_successful(): void
    {
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Viewer');
        $this->actingAs($user);
        $page = Livewire::test(SoundOnReviews::class);
        $run = $this->automaticRun();
        Http::fake(['*' => Http::response(['error' => 'CMS collection unavailable'], 422)]);
        app()->call([new QueueAutomaticPublishReleases($run->id), 'handle']);
        Queue::assertNothingPushed();
        $this->assertStringContainsString('CMS collection unavailable', $run->fresh()->summary_json['automatic_publish_error']);
        $page->call('pollCollection')->assertSee('Publish otomatis belum selesai.')
            ->assertSee('CMS collection unavailable')->assertDontSee('Publish dan Upload Release selesai');
    }

    public function test_auto_releases_appear_even_with_old_manual_table_snapshot_and_during_polling(): void
    {
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Viewer');
        $this->actingAs($user);
        Cache::put('draft-table-snapshot:'.$user->id, []);
        $page = Livewire::test(SoundOnReviews::class)->assertDontSee('Auto Visible Track');
        $run = $this->automaticRun();
        $this->fakeWorker([$this->release('visible', 'Auto Visible Track')]);
        app()->call([new QueueAutomaticPublishReleases($run->id), 'handle']);
        $page->call('pollCollection')->assertSee('Auto Visible Track');
        $item = PublishRelease::firstOrFail();
        $item->update(['status' => 'success', 'soundon_published_at' => now(), 'cms_uploaded_at' => now()]);
        $page->call('pollCollection')->assertSee('Publish dan Upload Release selesai');
    }
}
