<?php

declare(strict_types=1);

namespace App\Livewire\Automation;

use Illuminate\Support\Facades\Http;
use Livewire\Component;
use Throwable;
use App\Services\Automation\UpdateReleaseFeed;
use App\Actions\Automation\StopWorkForUpdate;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Cache;
use App\Services\Automation\UpdateBackup;
use App\Services\Automation\UpdateAttemptState;
use Livewire\Attributes\Locked;

class ApplicationUpdate extends Component
{
    public ?string $message = null;

    #[Locked]
    public string $currentVersion = '';

    #[Locked]
    public ?string $latestVersion = null;

    #[Locked]
    public ?string $latestTag = null;

    public ?string $releaseUrl = null;

    #[Locked]
    public ?string $installerName = null;

    #[Locked]
    public ?string $installerUrl = null;

    #[Locked]
    public ?string $installerSha256 = null;

    #[Locked]
    public bool $updateAvailable = false;

    #[Locked]
    public bool $installStarted = false;

    #[Locked]
    public bool $downloadReady = false;

    #[Locked]
    public bool $updateAttempted = false;

    #[Locked]
    public string $updateStage = 'idle';

    public function mount(): void
    {
        $environmentVersion = $this->normalizeVersion((string) config('automation.app_version', '1.1.40'));
        $bundledVersion = $this->normalizeVersion((string) config('automation.bundled_app_version', $environmentVersion));

        $this->currentVersion = version_compare($bundledVersion, $environmentVersion, '>')
            ? $bundledVersion
            : $environmentVersion;
        $this->restoreUpdateAttempt();
    }

    protected function restoreUpdateAttempt(): void
    {
        $attempt = app(UpdateAttemptState::class)->read();
        if (! $attempt || !version_compare((string) $attempt['version'], $this->currentVersion, '>')) return;
        $this->updateAttempted = true;
        $this->latestVersion = (string) $attempt['version'];
        $this->updateStage = (string) $attempt['stage'];
        $this->message = (string) $attempt['message'];
        if (in_array($this->updateStage, ['downloading', 'stopping', 'backup'], true)) {
            if (($attempt['updated_at'] ?? 0) < time() - 1900) {
                $this->setUpdateStage('failed', 'Proses update sebelumnya terputus sebelum installer dijalankan. Cek update dan coba kembali.');
            }
        }
    }

    protected function setUpdateStage(string $stage, string $message): void
    {
        $this->updateStage = $stage;
        $this->message = $message;
        app(UpdateAttemptState::class)->record((string) ($this->latestVersion ?: $this->currentVersion), $stage, $message);
    }

    public function checkForUpdate(): void
    {
        $repository = (string) config('automation.update_repository', '');
        $this->updateAvailable = false;
        $this->installerName = null;
        $this->installerUrl = null;
        $this->installerSha256 = null;
        $this->latestVersion = null;
        $this->latestTag = null;
        $this->releaseUrl = null;
        if (trim($repository) === '') {
            $this->message = \App\Support\SystemBranding::text('Repository update Dimensimatic belum dikonfigurasi.');

            return;
        }
        try {
            $release = app(UpdateReleaseFeed::class)->checkNow();
        } catch (Throwable $error) {
            $this->message = $error instanceof \RuntimeException ? $error->getMessage() : 'Gagal cek update dari GitHub. Periksa koneksi internet lalu coba lagi.';
            $this->updateAvailable = false;

            return;
        }

        $this->applyRelease($release);
    }

    protected function applyRelease(array $release): void
    {
        $this->latestTag = (string) ($release['tag_name'] ?? '');
        $this->releaseUrl = (string) ($release['html_url'] ?? '');
        $asset = collect($release['assets'] ?? [])->first(function (array $asset): bool {
            $name = (string) ($asset['name'] ?? '');

            return preg_match('/^Dimensimatic-Setup-v[0-9]+\.[0-9]+\.[0-9]+\.exe$/i', $name) === 1;
        });
        $this->installerName = $asset ? (string) ($asset['name'] ?? '') : null;
        $this->installerUrl = $asset ? (string) ($asset['browser_download_url'] ?? '') : null;
        $this->installerSha256 = preg_match('/^sha256:([a-f0-9]{64})$/i', (string) ($asset['digest'] ?? ''), $digest) ? strtolower($digest[1]) : null;
        $this->latestVersion = $this->extractVersion($this->latestTag)
            ?? $this->extractVersion((string) $this->installerName)
            ?? '0.0.0';
        if ($this->extractVersion($this->installerName) !== $this->latestVersion) $this->installerUrl = null;
        $this->updateAvailable = version_compare($this->latestVersion, $this->currentVersion, '>');

        if (! $this->updateAvailable) {
            $this->message = 'Aplikasi sudah versi terbaru.';

            return;
        }
        $this->message = $this->installerUrl
            ? 'Update tersedia: '.$this->latestTag
            : 'Update tersedia: '.$this->latestTag.', tetapi file installer tidak ditemukan di GitHub Release.';
    }

    public function requestInstall(): void
    {
        Gate::authorize('sessions.manage');
        $this->dispatch('show-update-confirmation');
    }

    public function retryUpdateCheck(): void
    {
        Gate::authorize('sessions.manage');
        $this->reset('installStarted', 'downloadReady', 'updateAttempted', 'updateStage');
        $this->checkForUpdate();
    }

    public function downloadAndInstall(bool $confirmed = false, bool $desktop = false): void
    {
        if (! $this->updateAvailable || blank($this->installerUrl) || blank($this->installerName)) {
            $this->message = 'Cek update terlebih dahulu. Installer GitHub Release belum tersedia.';

            return;
        }

        Gate::authorize('sessions.manage');
        if (!$confirmed) {
            $this->message = 'Konfirmasi diperlukan: update sistem dan hentikan semua pekerjaan terlebih dahulu.';
            return;
        }
        if ($this->installStarted) return;
        $repository = (string) config('automation.update_repository');
        $expectedUrl = "https://github.com/{$repository}/releases/download/{$this->latestTag}/{$this->installerName}";
        if ($this->installerUrl !== $expectedUrl || !version_compare((string) $this->latestVersion, $this->currentVersion, '>')) {
            $this->message = 'Sumber atau versi installer tidak valid. Cek update kembali.';
            return;
        }
        if (preg_match('/^Dimensimatic-Setup-v[0-9]+\.[0-9]+\.[0-9]+\.exe$/i', (string) $this->installerName) !== 1) {
            $this->message = \App\Support\SystemBranding::text('Installer harus merupakan paket Dimensimatic.');

            return;
        }

        $lock = Cache::store('file')->lock('dimensimatic-update-install:'.sha1(base_path()), 1900);
        if (!$lock->get()) { $this->message = 'Update lain sedang diproses.'; return; }
        try {
            // The installer can exceed PHP's desktop/web default time limit.
            // The HTTP download retains its own explicit network timeout.
            @set_time_limit(0);
            $attemptVersion = (string) $this->latestVersion;
            register_shutdown_function(static function () use ($attemptVersion, $lock): void {
                $fatal = error_get_last();
                if (!$fatal || !in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) return;
                try {
                    $state = app(UpdateAttemptState::class);
                    $attempt = $state->read();
                    if (($attempt['version'] ?? null) === $attemptVersion && in_array($attempt['stage'], ['downloading', 'stopping', 'backup'], true)) {
                        $state->record($attemptVersion, 'failed', 'Proses update terputus pada tahap '.$attempt['stage'].'. Installer belum dijalankan. Periksa storage/logs/laravel.log lalu cek update kembali.');
                    }
                } catch (Throwable) { /* Preserve the original fatal error. */ }
                try { $lock->release(); } catch (Throwable) { }
            });
            $this->updateAttempted = true;
            $this->setUpdateStage('downloading', 'Mengunduh dan memverifikasi paket update. Pekerjaan belum dihentikan.');
            $this->performDownloadAndInstall($desktop);
        } finally { $lock->release(); }
    }

    protected function performDownloadAndInstall(bool $desktop): void
    {
        try {
            $directory = storage_path('app/updates');
            if (! is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
            $path = $directory.DIRECTORY_SEPARATOR.basename($this->installerName);
            $verifiedDownload = $this->installerSha256 && is_file($path)
                && hash_equals($this->installerSha256, hash_file('sha256', $path));
            if (! $verifiedDownload) {
                Http::withHeaders(['User-Agent' => 'Dimensimatic-Updater'])
                    ->withOptions(['sink' => $path])->connectTimeout(15)->timeout(1800)->get($this->installerUrl)->throw();
            }
            if (! is_file($path) || (! app()->runningUnitTests() && (filesize($path) < 10_000_000 || file_get_contents($path, false, null, 0, 2) !== 'MZ'))) {
                @unlink($path);
                throw new \RuntimeException('Installer update tidak lengkap.');
            }
            if ($this->installerSha256 && !hash_equals($this->installerSha256, hash_file('sha256', $path))) {
                @unlink($path);
                throw new \RuntimeException('Checksum installer tidak cocok.');
            }
        } catch (Throwable $error) {
            $this->setUpdateStage('failed', 'Paket update belum siap: '.$error->getMessage(). ' Pekerjaan belum dihentikan.');

            return;
        }

        try {
            $this->setUpdateStage('stopping', 'Paket terverifikasi. Menghentikan jadwal otomatis dan seluruh worker.');
            app(StopWorkForUpdate::class)->handle();
            $this->setUpdateStage('backup', 'Seluruh worker sudah berhenti. Membuat cadangan database dan pengaturan.');
            app(UpdateBackup::class)->capture();
        } catch (Throwable $error) {
            $this->setUpdateStage('failed', 'Installer tidak dijalankan: '.($error->getMessage() ?: 'proses otomatis lain masih berjalan. Coba lagi sebentar lagi.').' Worker menyala kembali saat Anda memulai pekerjaan berikutnya.');
            return;
        }

        $this->downloadReady = true;
        if ($desktop && PHP_OS_FAMILY === 'Windows' && ! app()->runningUnitTests()) {
            // PHP runs as a child service of the desktop host. Hand the installer
            // path to WebView2 so the desktop process can launch it independently
            // and close itself immediately. Launching from this short-lived HTTP
            // request can dispose the child before its detached bootstrap runs.
            $this->installStarted = true;
            $this->setUpdateStage('handoff', 'Paket update v'.$this->latestVersion.' siap. Menunggu aplikasi desktop menjalankan installer dan menutup layanan.');
            $this->dispatch('dimensimatic-update-ready', path: $path);

            return;
        }

        $this->setUpdateStage('manual', 'Paket update v'.$this->latestVersion.' berhasil diunduh dan worker sudah berhenti. Halaman ini dibuka melalui browser, sehingga installer perlu dijalankan secara manual dari '. $path.'.');
    }

    public function reportInstallerLaunchFailure(string $reason = ''): void
    {
        Gate::authorize('sessions.manage');
        if (! $this->installStarted) return;
        $this->installStarted = false;
        $this->setUpdateStage('failed', 'Installer belum berhasil dijalankan. '.mb_substr($reason, 0, 500).' Paket tersedia di folder storage/app/updates. Jalankan installer secara manual setelah menutup aplikasi.');
    }

    public function render()
    {
        return view('livewire.automation.application-update');
    }

    protected function extractVersion(?string $value): ?string
    {
        if (preg_match('/(?:^|[^0-9])v?(\d+\.\d+\.\d+)(?:[^0-9]|$)/i', (string) $value, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    protected function normalizeVersion(string $version): string
    {
        return $this->extractVersion($version) ?? '0.0.0';
    }
}
