<?php

namespace Tests\Feature;

use App\Livewire\Automation\{Dashboard, ReleaseStatus, SoundOnReviews};
use App\Models\{AutomationRun, PublishRelease, ReleaseJob, User};
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class OperationCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessControlSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Viewer');
        $this->actingAs($user);
        Queue::fake();
    }

    private function release(AutomationRun $run, string $key, array $attributes = []): ReleaseJob
    {
        return ReleaseJob::create([...[
            'automation_run_id' => $run->id, 'soundfresh_release_id' => $key,
            'soundfresh_release_url' => 'https://dimensisuara.id/admin/releases/'.$key,
            'idempotency_key' => $key, 'release_title' => $key, 'status' => 'queued',
            'soundfresh_workflow_status' => 'uploading',
        ], ...$attributes]);
    }

    public function test_collection_and_upload_have_separate_completion_and_wait_for_all_uploads(): void
    {
        $run = AutomationRun::create(['status' => 'running', 'pending_found' => 2,
            'summary_json' => ['collection_pending' => true, 'pending_release_ids' => ['one', 'two']]]);
        $one = $this->release($run, 'one', ['status' => 'completed', 'soundon_draft_id' => 'draft-one']);
        $two = $this->release($run, 'two');
        $page = Livewire::test(Dashboard::class)->set('monitorRunId', $run->id)
            ->assertDontSee('Pengambilan rilisan selesai')->assertDontSee('Antrean upload Aggregator selesai');
        $run->update(['summary_json' => ['collection_pending' => false, 'pending_release_ids' => ['one', 'two'],
            'selected_release_job_ids' => [$one->id, $two->id]]]);
        $page->call('refreshMonitor')->assertSee('Pengambilan rilisan selesai')->assertDontSee('Antrean upload Aggregator selesai');
        $two->update(['status' => 'failed']);
        $page->call('refreshMonitor')->assertSee('Antrean upload Aggregator selesai')->assertSee('perlu perhatian')
            ->assertSee('1 berhasil dibuatkan draft')->assertSee('1 perlu diperiksa');
        $two->update(['status' => 'queued']);
        $page->call('refreshMonitor')->assertDontSee('Antrean upload Aggregator selesai');
    }

    public function test_scan_completion_includes_unfiltered_missing_and_failed_counts(): void
    {
        $run = AutomationRun::create(['status' => 'running', 'pending_found' => 3,
            'summary_json' => ['purpose' => 'soundon_status_check']]);
        $this->release($run, 'found', ['soundon_check_status' => 'detected']);
        $this->release($run, 'missing', ['soundon_check_status' => 'not_found']);
        $last = $this->release($run, 'error', ['soundon_check_status' => 'checking']);
        $page = Livewire::test(ReleaseStatus::class)->set('statusRunId', $run->id)
            ->set('search', 'does not match')->assertDontSee('Pemeriksaan status rilis selesai');
        $run->update(['status' => 'completed']);
        $page->call('$refresh')->assertDontSee('Pemeriksaan status rilis selesai');
        $last->update(['soundon_check_status' => 'failed']);
        $page->call('$refresh')->assertSee('Pemeriksaan status rilis selesai')->assertSee('3 / 3 rilisan selesai diperiksa')
            ->assertSee('1 ditemukan')->assertSee('1 tidak ditemukan')->assertSee('1 gagal atau dihentikan');
    }

    public function test_zero_result_scan_reports_completion_but_failed_scan_does_not(): void
    {
        $run = AutomationRun::create(['status' => 'completed', 'pending_found' => 0,
            'summary_json' => ['purpose' => 'soundon_status_check']]);
        $page = Livewire::test(ReleaseStatus::class)->set('statusRunId', $run->id)
            ->assertSee('Pemeriksaan status rilis selesai')->assertSee('0 / 0 rilisan');
        $run->update(['status' => 'failed']);
        $page->call('$refresh')->assertDontSee('Pemeriksaan status rilis selesai');
    }

    public function test_publish_waits_for_cms_and_keeps_completion_after_page_reload(): void
    {
        $item = PublishRelease::create(['draft_id' => 'completion-draft', 'draft_url' => 'https://www.soundon.global/library/list',
            'title' => 'Completion Song', 'artist' => 'QA Artist', 'cms_release_url' => 'https://dimensisuara.id/admin/releases/1',
            'status' => 'draft']);
        $page = Livewire::test(SoundOnReviews::class)->set('selectedIds', [$item->id])->call('publishSelected')
            ->assertDontSee('Publish dan Upload Release selesai');
        $item->update(['status' => 'updating_cms', 'soundon_published_at' => now()]);
        $page->call('$refresh')->assertDontSee('Publish dan Upload Release selesai');
        $item->update(['status' => 'success', 'cms_uploaded_at' => now()]);
        $page->call('$refresh')->assertSee('Publish dan Upload Release selesai')->assertSee('1 berhasil di Aggregator');
        Livewire::test(SoundOnReviews::class)->assertSee('Publish dan Upload Release selesai');
        $item->update(['status' => 'failed', 'cms_uploaded_at' => null]);
        $page->call('$refresh')->assertSee('perlu perhatian')->assertSee('1 gagal');
        $page->set('selectedIds', [$item->id])->call('publishSelected')->assertDontSee('Publish dan Upload Release selesai');
    }

    public function test_verification_completion_waits_for_last_cms_update(): void
    {
        $run = AutomationRun::create(['status' => 'completed']);
        $one = $this->release($run, 'verify-one', ['soundfresh_verify_status' => 'success']);
        $two = $this->release($run, 'verify-two', ['soundfresh_verify_status' => 'sending']);
        $page = Livewire::test(ReleaseStatus::class)->set('verificationJobIds', [$one->id, $two->id])
            ->assertDontSee('Update UPC dan ISRC selesai');
        $two->update(['soundfresh_verify_status' => 'failed']);
        $page->call('$refresh')->assertSee('Update UPC dan ISRC selesai')->assertSee('1 berhasil')->assertSee('1 gagal');
    }

    public function test_new_publish_batch_does_not_count_previous_completed_releases(): void
    {
        $items = collect(['a', 'b'])->map(fn ($key) => PublishRelease::create([
            'draft_id' => $key, 'draft_url' => 'https://www.soundon.global/library/list',
            'title' => $key, 'artist' => 'QA', 'cms_release_url' => 'https://dimensisuara.id/admin/releases/'.$key, 'status' => 'draft',
        ]));
        $page = Livewire::test(SoundOnReviews::class)->set('selectedIds', $items->pluck('id')->all())->call('publishSelected');
        $items[0]->update(['status' => 'success', 'soundon_published_at' => now(), 'cms_uploaded_at' => now()]);
        $items[1]->update(['status' => 'failed']);
        $page->call('$refresh')->assertSee('Publish dan Upload Release selesai');
        $page->set('selectedIds', [$items[1]->id])->call('publishSelected')->assertSet('publishBatchIds', [$items[1]->id]);
    }
}
