<?php

namespace App\Console\Commands;

use App\Actions\Automation\StopWorkForUpdate;
use App\Models\AutomationSetting;
use App\Models\PublishRelease;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClearWorkingData extends Command
{
    protected $signature = 'automation:clear-working-data';

    protected $description = 'Kosongkan data kerja Pengambilan rilisan, Cek status rilis, dan Submit rilis saat aplikasi dibuka.';

    /** Accounts, sessions, settings, mappings, users and soundon_links are never touched. */
    public function handle(): int
    {
        // Schedule locks left by a closed app would silence those tasks for up to 24 hours.
        $this->callSilently('schedule:clear-cache');
        if (Cache::pull(StopWorkForUpdate::RESUME_KEY)) {
            AutomationSetting::current()->update(['automatic_run_enabled' => true]);
        }
        // A publish that is still running would lose its row mid-flight (and its Submit would be repeated).
        if (Schema::hasTable('publish_releases') && PublishRelease::whereIn('status', ['publishing', 'updating_cms'])->where('updated_at', '>', now()->subMinutes(10))->exists()) {
            $this->info('Publish sedang berjalan; data kerja tidak dikosongkan.');

            return self::SUCCESS;
        }
        // Stale pid files could point at a recycled process id; services rewrite them on start.
        foreach (glob(storage_path('app/*.pid')) ?: [] as $pidFile) {
            @unlink($pidFile);
        }
        DB::transaction(function (): void {
            foreach (['automation_artifacts', 'automation_events', 'release_assets', 'release_jobs', 'automation_runs', 'publish_releases', 'failed_jobs'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            if (Schema::hasTable('jobs')) {
                DB::table('jobs')->whereIn('queue', ['release-automation', 'cms-verification', 'identifier-updates', 'status-checks', 'default'])->delete();
            }
        });
        $this->info('Data kerja dikosongkan.');

        return self::SUCCESS;
    }
}
