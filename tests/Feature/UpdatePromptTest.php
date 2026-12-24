<?php

namespace Tests\Feature;

use App\Actions\Automation\StopWorkForUpdate;
use App\Livewire\Automation\ApplicationUpdatePrompt;
use App\Models\AutomationRun;
use App\Models\AutomationSetting;
use App\Models\PublishRelease;
use App\Models\ReleaseJob;
use App\Models\User;
use App\Services\Automation\UpdateBackup;
use App\Services\Automation\UpdateReleaseFeed;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class UpdatePromptTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        return $admin;
    }

    private function release(?string $digest = null): array
    {
        return ['tag_name' => 'v9.9.9', 'assets' => [[
            'name' => 'Dimensimatic-Setup-v9.9.9.exe',
            'browser_download_url' => 'https://github.com/fachry2204/dimensimatic/releases/download/v9.9.9/Dimensimatic-Setup-v9.9.9.exe',
            'digest' => $digest,
        ]]];
    }

    public function test_notification_uses_cached_release_and_dismissal_has_no_worker_side_effect(): void
    {
        $this->admin();
        $this->mock(UpdateReleaseFeed::class, fn ($m) => $m->shouldReceive('snapshot')->andReturn(['release' => $this->release()]));
        $this->mock(StopWorkForUpdate::class, fn ($m) => $m->shouldNotReceive('handle'));
        Http::fake();
        $prompt = Livewire::test(ApplicationUpdatePrompt::class)->call('refreshNotification')
            ->assertSet('showModal', true)->assertSee('menghentikan semua pekerjaan')
            ->call('dismiss')->assertSet('showModal', false)
            ->call('refreshNotification')->assertSet('showModal', false);
        Http::assertNothingSent();
    }

    public function test_confirmation_is_required_and_bad_checksum_never_stops_work(): void
    {
        $this->admin();
        Http::fake(['*releases/latest' => Http::response($this->release('sha256:'.str_repeat('0', 64))), '*9.9.9.exe' => Http::response('downloaded bytes')]);
        $this->mock(StopWorkForUpdate::class, fn ($m) => $m->shouldNotReceive('handle'));
        $this->mock(UpdateBackup::class, fn ($m) => $m->shouldNotReceive('capture'));
        Livewire::test(ApplicationUpdatePrompt::class)->call('openConfirmation')
            ->call('downloadAndInstall')->assertSee('Konfirmasi diperlukan')
            ->call('downloadAndInstall', true)->assertSee('Checksum installer tidak cocok')
            ->assertSet('downloadReady', false);
    }

    public function test_download_failure_keeps_workers_running(): void
    {
        $this->admin();
        Http::fake(['*releases/latest' => Http::response($this->release()), '*9.9.9.exe' => Http::response('unavailable', 503)]);
        $this->mock(StopWorkForUpdate::class, fn ($m) => $m->shouldNotReceive('handle'));
        Livewire::test(ApplicationUpdatePrompt::class)->call('openConfirmation')->call('downloadAndInstall', true)
            ->assertSet('downloadReady', false)->assertSee('Pekerjaan belum dihentikan');
    }

    public function test_polling_and_page_reload_keep_failure_visible_until_explicit_retry(): void
    {
        $this->admin();
        $this->mock(UpdateReleaseFeed::class, function ($m) {
            $m->shouldReceive('checkNow')->twice()->andReturn($this->release());
            $m->shouldNotReceive('snapshot');
        });
        Http::fake(['*' => Http::response('download unavailable', 503)]);
        $page = Livewire::test(ApplicationUpdatePrompt::class)->call('openConfirmation')->call('downloadAndInstall', true)
            ->assertSet('updateStage', 'failed')->assertSee('Paket update belum siap')
            ->call('refreshNotification')->assertSet('updateStage', 'failed')->assertSee('Paket update belum siap');
        Livewire::test(ApplicationUpdatePrompt::class)->assertSet('showModal', true)
            ->assertSee('Update belum selesai')->assertSee('Paket update belum siap')->assertSee('Cek ulang update');
        $page->call('retryUpdateCheck')->assertSet('updateStage', 'idle')->assertSet('updateAvailable', true)
            ->assertSee('Ya, update dan hentikan pekerjaan');
    }

    public function test_running_worker_blocks_installer_and_leaves_scheduling_disabled(): void
    {
        $this->admin();
        \Illuminate\Support\Sleep::fake();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($socket);
        config(['automation.worker_url' => 'http://'.stream_socket_get_name($socket, false)]);
        AutomationSetting::current()->update(['automatic_run_enabled' => true]);
        Http::fake(['*releases/latest' => Http::response($this->release()), '*9.9.9.exe' => Http::response('downloaded bytes')]);
        $this->mock(UpdateBackup::class, fn ($m) => $m->shouldNotReceive('capture'));
        try {
            Livewire::test(ApplicationUpdatePrompt::class)->call('openConfirmation')->call('downloadAndInstall', true)
                ->assertSet('updateStage', 'failed')->assertSet('installStarted', false)
                ->assertSee('Sebagian worker belum berhenti');
            $this->assertFalse(AutomationSetting::current()->automatic_run_enabled);
        } finally { fclose($socket); }
    }

    public function test_retry_reuses_only_download_with_matching_release_checksum(): void
    {
        $this->admin();
        $bytes = 'verified installer bytes '.bin2hex(random_bytes(8));
        Http::fake(['*releases/latest' => Http::response($this->release('sha256:'.hash('sha256', $bytes))), '*9.9.9.exe' => Http::response($bytes)]);
        $this->mock(StopWorkForUpdate::class, fn ($m) => $m->shouldReceive('handle')->twice()->andThrow(new \RuntimeException('worker busy')));
        Livewire::test(ApplicationUpdatePrompt::class)->call('openConfirmation')
            ->call('downloadAndInstall', true)->assertSee('worker busy')
            ->call('downloadAndInstall', true)->assertSee('worker busy');
        Http::assertSentCount(2);
    }

    public function test_native_launch_failure_is_persisted_as_failure_instead_of_success(): void
    {
        $this->admin();
        $component = new \App\Livewire\Automation\ApplicationUpdate;
        $component->latestVersion = '9.9.9';
        $component->installStarted = true;
        $component->reportInstallerLaunchFailure('Windows menolak proses installer');
        $this->assertFalse($component->installStarted);
        $this->assertSame('failed', $component->updateStage);
        Livewire::test(ApplicationUpdatePrompt::class)->assertSee('Update belum selesai')->assertSee('Windows menolak proses installer');
    }

    public function test_stop_for_update_preserves_completed_work_and_disables_scheduling(): void
    {
        $this->admin();
        AutomationSetting::current()->update(['automatic_run_enabled' => true]);
        $run = AutomationRun::create(['status' => 'running']);
        $job = ReleaseJob::create(['automation_run_id' => $run->id, 'soundfresh_release_id' => 'update-test', 'soundfresh_release_url' => 'https://example.test/release', 'idempotency_key' => 'update-test', 'status' => 'running', 'soundon_check_status' => 'checking', 'soundfresh_verify_status' => 'sending']);
        $done = ReleaseJob::create(['automation_run_id' => $run->id, 'soundfresh_release_id' => 'update-done', 'soundfresh_release_url' => 'https://example.test/done', 'idempotency_key' => 'update-done', 'status' => 'completed']);
        $publish = PublishRelease::create(['draft_id' => 'update-test', 'draft_url' => 'https://example.test/draft', 'title' => 'Test', 'artist' => 'Test', 'status' => 'publishing']);
        foreach (['release-automation', 'status-checks', 'cms-verification', 'default'] as $queue) DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);
        app(StopWorkForUpdate::class)->handle();
        $this->assertTrue(\Illuminate\Support\Facades\Cache::get(StopWorkForUpdate::RESUME_KEY));
        $this->assertFalse(AutomationSetting::current()->automatic_run_enabled);
        $this->assertSame('stopped', $run->fresh()->status->value);
        $this->assertSame('stopped', $job->fresh()->status->value);
        $this->assertSame('stopped', $job->fresh()->soundon_check_status);
        $this->assertSame('failed', $job->fresh()->soundfresh_verify_status);
        $this->assertSame('completed', $done->fresh()->status->value);
        $this->assertSame('failed', $publish->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_sqlite_snapshot_captures_committed_data_and_admin_password_survives_bootstrap(): void
    {
        $this->admin();
        $user = User::factory()->create(['username' => 'admin', 'password' => 'preserved-secret']);
        $hash = $user->password;
        $this->artisan('dimensimatic:bootstrap')->assertSuccessful();
        $this->assertSame($hash, $user->fresh()->password);
        $source = new \PDO('sqlite::memory:');
        $source->exec('CREATE TABLE proof (value TEXT); INSERT INTO proof VALUES ("preserved")');
        $target = storage_path('logs/update-snapshot-test-'.bin2hex(random_bytes(4)).'.sqlite');
        try {
            app(UpdateBackup::class)->snapshotDatabase($source, $target);
            $backup = new \PDO('sqlite:'.$target);
            $this->assertSame('preserved', $backup->query('SELECT value FROM proof')->fetchColumn());
            $backup = null;
        } finally { @unlink($target); }
    }
}
