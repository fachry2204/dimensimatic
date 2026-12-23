<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Automation\ApplicationUpdate;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;
use App\Models\User;

final class ApplicationUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_repository_error_explains_access_instead_of_blaming_internet(): void
    {
        $this->actingAs(User::factory()->create());
        config(['automation.update_repository' => 'fachry2204/dimensimatic']);
        Http::fake(['*' => Http::response(['message' => 'Not Found'], 404)]);
        Livewire::test(ApplicationUpdate::class)
            ->call('checkForUpdate')->assertSet('updateAvailable', false)
            ->assertSet('latestVersion', null)->assertSet('releaseUrl', null)
            ->assertSee('HTTP 404')->assertSee('Repository mungkin privat');
    }

    public function test_github_rate_limit_is_reported_separately(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake(['*' => Http::response(['message' => 'API rate limit exceeded'], 403)]);
        Livewire::test(ApplicationUpdate::class)->call('checkForUpdate')
            ->assertSet('updateAvailable', false)->assertSee('HTTP 403')
            ->assertSee('GitHub membatasi atau menolak akses update');
    }

    public function test_rate_limited_api_falls_back_to_the_public_release_page(): void
    {
        $this->actingAs(User::factory()->create());
        $page = 'https://github.com/fachry2204/dimensimatic/releases';
        $exe = "{$page}/download/v99.0.0/Dimensimatic-Setup-v99.0.0.exe";
        Http::fake([
            'https://api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 403),
            "{$page}/latest" => Http::response('', 302, ['Location' => "{$page}/tag/v99.0.0"]),
            "{$exe}.sha256" => Http::response(str_repeat('a', 64)." *Dimensimatic-Setup-v99.0.0.exe\n"),
        ]);
        Livewire::test(ApplicationUpdate::class)->call('checkForUpdate')
            ->assertSet('updateAvailable', true)->assertSet('latestVersion', '99.0.0')
            ->assertSet('installerUrl', $exe)->assertSet('installerSha256', str_repeat('a', 64));
    }

    public function test_default_update_feed_uses_dimensimatic_when_environment_value_is_empty(): void
    {
        $environment = \Illuminate\Support\Env::getRepository();
        $previous = $environment->get('DIMENSIMATIC_UPDATE_REPOSITORY');
        $environment->set('DIMENSIMATIC_UPDATE_REPOSITORY', '');
        try {
            $configuration = require config_path('automation.php');
            $this->assertSame('fachry2204/dimensimatic', $configuration['update_repository']);
        } finally {
            if ($previous === null) {
                $environment->clear('DIMENSIMATIC_UPDATE_REPOSITORY');
            } else {
                $environment->set('DIMENSIMATIC_UPDATE_REPOSITORY', $previous);
            }
        }
    }

    public function test_unconfigured_repository_does_not_contact_another_products_update_feed(): void
    {
        $this->actingAs(User::factory()->create());
        config(['automation.update_repository' => '']);
        Http::fake();
        Livewire::test(ApplicationUpdate::class)->call('checkForUpdate')
            ->assertSet('updateAvailable', false)
            ->assertSee('Repository update DimensiMatic belum dikonfigurasi');
        Http::assertNothingSent();
    }

    public function test_updater_rejects_soundmatic_installer_from_a_mixed_release(): void
    {
        $this->actingAs(User::factory()->create());
        config(['automation.update_repository' => 'example/releases']);
        Http::fake(['*' => Http::response([
            'tag_name' => 'v99.0.0',
            'assets' => [['name' => 'SoundMatic-Setup-v99.0.0.exe', 'browser_download_url' => 'https://example.com/old.exe']],
        ])]);
        Livewire::test(ApplicationUpdate::class)->call('checkForUpdate')
            ->assertSet('installerName', null)->assertSet('installerUrl', null)
            ->call('downloadAndInstall')->assertSee('Cek update terlebih dahulu');
        Http::assertSentCount(1);
    }

    public function test_admin_can_see_latest_github_update_and_run_installer_download(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        config([
            'automation.app_version' => '1.1.40',
            'automation.bundled_app_version' => '1.1.40',
            'automation.update_repository' => 'fachry2204/dimensimatic',
        ]);
        Http::fake([
            'https://api.github.com/repos/fachry2204/dimensimatic/releases/latest' => Http::response([
                'tag_name' => 'v1.1.41',
                'html_url' => 'https://github.com/fachry2204/dimensimatic/releases/tag/v1.1.41',
                'assets' => [[
                    'name' => 'Dimensimatic-Setup-v1.1.41.exe',
                    'browser_download_url' => 'https://github.com/fachry2204/dimensimatic/releases/download/v1.1.41/Dimensimatic-Setup-v1.1.41.exe',
                ]],
            ]),
            'https://github.com/fachry2204/dimensimatic/releases/download/v1.1.41/Dimensimatic-Setup-v1.1.41.exe' => Http::response('installer-binary'),
        ]);

        $this->mock(\App\Services\Automation\UpdateBackup::class, fn ($mock) => $mock->shouldReceive('capture')->once()->andReturn('test-backup'));
        Livewire::test(ApplicationUpdate::class)
            ->assertSee('Update Aplikasi')
            ->call('checkForUpdate')
            ->assertSet('latestVersion', '1.1.41')
            ->assertSet('updateAvailable', true)
            ->assertSee('Update tersedia: v1.1.41')
            ->call('downloadAndInstall', true)
            ->assertSet('updateStage', 'manual')
            ->assertSee('worker sudah berhenti')->assertSee('installer perlu dijalankan secara manual');

        $this->assertFileExists(storage_path('app/updates/Dimensimatic-Setup-v1.1.41.exe'));
        $this->assertSame('installer-binary', file_get_contents(storage_path('app/updates/Dimensimatic-Setup-v1.1.41.exe')));
    }

    public function test_installed_version_prefers_newer_bundled_version_over_stale_environment_value(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        config(['automation.app_version' => '1.1.57']);

        Livewire::test(ApplicationUpdate::class)
            ->assertSet('currentVersion', config('automation.bundled_app_version'))
            ->assertSee('v'.config('automation.bundled_app_version'));
    }

    public function test_installer_updates_version_without_rotating_existing_credentials(): void
    {
        $source = file_get_contents(base_path('scripts/installer/Program.cs'));

        $this->assertStringContainsString('ReadEnvironmentValue(File.ReadAllText(installTemplatePath), "DIMENSIMATIC_APP_VERSION")', $source);
        $this->assertStringContainsString('UpsertEnvironmentValue(existingApp, "DIMENSIMATIC_APP_VERSION", newVersion)', $source);
        $this->assertStringContainsString('Never rotate it during an', $source);
        $this->assertStringContainsString('UpsertEnvironmentValue(existingApp, "DIMENSIMATIC_UPDATE_REPOSITORY", "fachry2204/dimensimatic")', $source);
    }

    public function test_desktop_host_launches_downloaded_installer_and_closes_application(): void
    {
        $componentSource = file_get_contents(base_path('app/Livewire/Automation/ApplicationUpdate.php'));
        $viewSource = file_get_contents(resource_path('views/livewire/automation/partials/update-handoff.blade.php'));
        $desktopSource = file_get_contents(base_path('scripts/desktop/Program.cs'));

        $this->assertStringContainsString("dispatch('dimensimatic-update-ready'", $componentSource);
        $this->assertStringContainsString('bridge.postMessage', $viewSource);
        $this->assertStringContainsString('WebMessageReceived +=', $desktopSource);
        $this->assertStringContainsString('TryLaunchUpdateInstaller', $desktopSource);
        $this->assertStringContainsString('ArgumentList.Add("--silent-update")', $desktopSource);
        $this->assertStringContainsString('ArgumentList.Add("--detached")', $desktopSource);
        $this->assertStringContainsString('BeginInvoke(Close)', $desktopSource);
    }

    public function test_installer_never_kills_the_desktop_tree_it_was_started_from(): void
    {
        $source = file_get_contents(base_path('scripts/installer/Program.cs'));
        $hostShutdown = strstr(strstr($source, 'private static async Task StopRunningApplication'), 'private static async Task StopOwnedRuntimeProcesses', true)
            .strstr(strstr($source, 'private static async Task WaitOrKill'), 'private static string[] LockedFiles', true);

        $this->assertStringContainsString('process.Kill();', $hostShutdown);
        $this->assertStringNotContainsString('Kill(entireProcessTree', $hostShutdown);
        $this->assertStringContainsString('Path.Combine(target, "Dimensimatic.exe"),', $source);
    }

    public function test_installer_schedules_downloaded_executable_for_deletion(): void
    {
        $source = file_get_contents(base_path('scripts/installer/Program.cs'));

        $this->assertStringContainsString('ScheduleSelfDelete();', $source);
        $this->assertStringContainsString('private static void ScheduleSelfDelete()', $source);
        $this->assertStringContainsString('File.WriteAllLines(script', $source);
        $this->assertStringContainsString('del /F /Q ""%~f0""', $source);
    }

    public function test_installer_persists_failure_diagnostics(): void
    {
        $source = file_get_contents(base_path('scripts/installer/Program.cs'));

        $this->assertStringContainsString('"Dimensimatic",', $source);
        $this->assertStringContainsString('"installer.log"', $source);
        $this->assertStringContainsString('Log("Instalasi gagal: " + error);', $source);
        $this->assertStringContainsString('Log: " + InstallerLogPath', $source);
    }

    public function test_update_page_shows_download_progress_and_automatic_flow(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        Livewire::actingAs($admin)
            ->test(ApplicationUpdate::class)
            ->assertSee('Progress download update')
            ->assertSee('worker berhenti, dan cadangan siap')
            ->assertSee('Jika halaman dibuka melalui browser, jalankan file installer secara manual.');
    }

    public function test_version_can_be_recovered_from_installer_name_when_release_tag_is_malformed(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        config([
            'automation.app_version' => '1.1.41',
            'automation.bundled_app_version' => '1.1.41',
            'automation.update_repository' => 'fachry2204/dimensimatic',
        ]);
        Http::fake([
            'https://api.github.com/repos/fachry2204/dimensimatic/releases/latest' => Http::response([
                'tag_name' => 'Dimensimatic-Setup-v1.1.42',
                'assets' => [[
                    'name' => 'Dimensimatic-Setup-v1.1.42.exe',
                    'browser_download_url' => 'https://github.com/fachry2204/dimensimatic/releases/download/v1.1.42/Dimensimatic-Setup-v1.1.42.exe',
                ]],
            ]),
        ]);

        Livewire::test(ApplicationUpdate::class)
            ->call('checkForUpdate')
            ->assertSet('latestVersion', '1.1.42')
            ->assertSet('updateAvailable', true);
    }

    public function test_no_update_message_when_github_version_is_not_newer(): void
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->actingAs($admin);
        config([
            'automation.app_version' => '1.1.40',
            'automation.bundled_app_version' => '1.1.40',
            'automation.update_repository' => 'fachry2204/dimensimatic',
        ]);
        Http::fake([
            'https://api.github.com/repos/fachry2204/dimensimatic/releases/latest' => Http::response([
                'tag_name' => 'v1.1.40',
                'assets' => [],
            ]),
        ]);

        Livewire::test(ApplicationUpdate::class)
            ->call('checkForUpdate')
            ->assertSet('updateAvailable', false)
            ->assertSet('message', 'Aplikasi sudah versi terbaru.');
    }
}
