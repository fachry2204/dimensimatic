<?php

namespace App\Actions\Automation;

use App\Models\AutomationRun;
use App\Models\AutomationSetting;
use App\Models\PublishRelease;
use App\Models\ReleaseJob;
use App\Services\Automation\LocalSystemManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;

class StopWorkForUpdate
{
    /** Set while an update keeps the schedule off; the next app start turns it on again. */
    public const RESUME_KEY = 'automatic-run-resume-after-update';

    public function handle(): void
    {
        // Share the scheduler's cycle lock before stopping its consumers, so a
        // scheduled tick cannot enqueue new work between shutdown and backup.
        Cache::lock('automation:automatic-cycle', 120)->block(90, function (): void {
            if (AutomationSetting::current()->automatic_run_enabled) Cache::forever(self::RESUME_KEY, true);
            AutomationSetting::current()->update(['automatic_run_enabled' => false]);
            // Windows can keep a killed worker's port and lock for a moment, so check again before giving up.
            for ($attempt = 1; ; $attempt++) {
                $status = app(LocalSystemManager::class)->stopAllWorkers();
                $running = array_keys(array_filter(['browser worker' => $status['worker'], 'antrean rilisan' => $status['release_workers'],
                    'antrean cek status' => $status['status_workers'], 'antrean Dimensi Suara' => $status['cms_workers']]));
                if ($running === []) break;
                if ($attempt === 5) throw new RuntimeException('Sebagian worker belum berhenti: '.implode(', ', $running).'. Installer tidak dijalankan.');
                Sleep::for(2)->seconds();
            }
            DB::transaction(function () {
                AutomationSetting::current()->update(['automatic_run_enabled' => false]);
                AutomationRun::whereIn('status', ['running', 'queued', 'paused'])->update(['status' => 'stopped', 'stop_requested_at' => now(), 'finished_at' => now()]);
                ReleaseJob::whereIn('status', ['running', 'queued'])->update(['status' => 'stopped', 'finished_at' => now()]);
                ReleaseJob::whereIn('soundon_check_status', ['queued', 'checking'])->update(['soundon_check_status' => 'stopped', 'soundon_check_error' => 'Dihentikan untuk update sistem.', 'soundon_check_finished_at' => now()]);
                ReleaseJob::whereIn('soundfresh_verify_status', ['sending', 'rejecting'])->update(['soundfresh_verify_status' => 'failed', 'soundfresh_verify_error' => 'Dihentikan untuk update sistem.']);
                PublishRelease::whereIn('status', ['queued', 'publishing', 'updating_cms'])->update(['status' => 'failed', 'error' => 'Dihentikan untuk update sistem. Periksa hasil di Aggregator sebelum melanjutkan.', 'progress_message' => 'Dihentikan untuk update']);
                DB::table('jobs')->whereIn('queue', ['release-automation', 'status-checks', 'cms-verification', 'identifier-updates', 'default'])->delete();
            });
        });
    }
}
