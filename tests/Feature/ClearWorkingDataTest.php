<?php

namespace Tests\Feature;

use App\Models\AutomationAccount;
use App\Models\AutomationRun;
use App\Models\PublishRelease;
use App\Models\ReleaseJob;
use App\Models\SoundOnLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClearWorkingDataTest extends TestCase
{
    use RefreshDatabase;

    private function releaseJob(array $attributes = []): ReleaseJob
    {
        $run = AutomationRun::create(['status' => 'completed']);

        return ReleaseJob::create(array_merge([
            'automation_run_id' => $run->id, 'status' => 'completed', 'checkpoint' => 'completed',
            'soundfresh_release_id' => 'cms-77', 'soundfresh_release_url' => 'https://dimensisuara.id/admin/releases/77',
            'idempotency_key' => 'clear-'.$run->id, 'release_title' => 'Old Release',
        ], $attributes));
    }

    public function test_command_empties_working_data_but_keeps_accounts_and_saved_links(): void
    {
        $this->releaseJob();
        PublishRelease::create(['draft_id' => 'cms-77', 'draft_url' => 'https://www.soundon.global/library/list', 'title' => 'Old', 'artist' => 'A', 'status' => 'draft']);
        AutomationAccount::create(['platform' => 'soundon', 'name' => 'soundon', 'status' => 'active', 'last_authenticated_at' => now(), 'session_state_encrypted' => ['cookies' => []]]);
        SoundOnLink::remember('cms-77', ['draft_url' => 'https://www.soundon.global/library/draft/abc']);

        $this->artisan('automation:clear-working-data')->assertSuccessful();

        $this->assertSame(0, ReleaseJob::count());
        $this->assertSame(0, AutomationRun::count());
        $this->assertSame(0, PublishRelease::count());
        $this->assertSame(1, AutomationAccount::count());
        $this->assertSame('https://www.soundon.global/library/draft/abc', SoundOnLink::where('cms_release_id', 'cms-77')->value('draft_url'));
    }

    public function test_saved_draft_link_is_kept_per_release_and_replaced_by_the_release_link_after_submit(): void
    {
        $job = $this->releaseJob();
        $job->update(['soundon_draft_url' => 'https://www.soundon.global/library/draft/abc']);
        $this->assertSame('https://www.soundon.global/library/draft/abc', SoundOnLink::where('cms_release_id', 'cms-77')->value('draft_url'));

        $job->update(['soundon_release_status' => 'under_review', 'soundon_draft_url' => 'https://www.soundon.global/library/release/xyz']);
        $this->assertSame('https://www.soundon.global/library/release/xyz', SoundOnLink::where('cms_release_id', 'cms-77')->value('release_url'));
    }

    public function test_saved_link_is_removed_once_the_cms_shows_the_release_as_released(): void
    {
        SoundOnLink::remember('cms-77', ['release_url' => 'https://www.soundon.global/library/release/xyz']);
        SoundOnLink::forgetRelease('cms-77');
        $this->assertSame(0, SoundOnLink::count());
    }

    public function test_pid_files_are_removed_and_running_publish_blocks_the_clean_up(): void
    {
        $pid = storage_path('app/zz-test-worker.pid');
        file_put_contents($pid, '123');
        $this->releaseJob();

        $this->artisan('automation:clear-working-data')->assertSuccessful();
        $this->assertFileDoesNotExist($pid);
        $this->assertSame(0, ReleaseJob::count());

        $this->releaseJob(['idempotency_key' => 'clear-2']);
        PublishRelease::create(['draft_id' => 'cms-1', 'draft_url' => 'x', 'title' => 'T', 'artist' => 'A', 'status' => 'publishing']);
        $this->artisan('automation:clear-working-data')->assertSuccessful();
        $this->assertSame(1, ReleaseJob::count());
        $this->assertSame(1, PublishRelease::count());
    }
}
