<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AutomationRunStatus;
use App\Jobs\CollectPendingSoundfreshReleases;
use App\Jobs\QueueSoundOnStatusChecks;
use App\Jobs\QueueAutomaticPublishReleases;
use App\Models\AutomationRun;
use App\Models\AutomationSetting;
use App\Models\PublishRelease;
use App\Models\ReleaseJob;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class RunAutomaticAutomation extends Command
{
    protected $signature = 'dimensimatic:auto-run';

    protected $description = 'Collect releases, check status, and publish CMS Under Review releases on the configured schedule.';

    public function handle(): int
    {
        // Protect manual invocations too, not just Laravel's scheduler.
        $result = Cache::lock('automation:automatic-cycle', 120)->get(fn () => $this->runCycle());
        return $result === false ? self::SUCCESS : $result;
    }

    private function runCycle(): int
    {
        $setting = AutomationSetting::current();
        if (! $setting->automatic_run_enabled) {
            $this->components->info('Otomatis berjalan nonaktif.');

            return self::SUCCESS;
        }

        $now = now();
        if (! $this->withinActiveHours($now->copy()->timezone(config('automation.release_timezone')), (string) $setting->automatic_run_start_time, (string) $setting->automatic_run_end_time)) {
            $this->components->info('Di luar jam otomatis berjalan.');

            return self::SUCCESS;
        }

        $lastRun = $setting->automatic_run_last_started_at;
        if ($lastRun && $lastRun->diffInMinutes($now) < $setting->automatic_run_interval_minutes) {
            $this->components->info('Interval otomatis belum tercapai.');

            return self::SUCCESS;
        }

        $activeRunExists = AutomationRun::query()
            ->whereIn('status', [AutomationRunStatus::Queued, AutomationRunStatus::Running, AutomationRunStatus::Paused])
            ->exists();
        $queuedJobsExist = DB::table('jobs')->whereIn('queue', ['release-automation', 'status-checks', 'cms-verification', 'identifier-updates'])->exists();
        $publishActive = PublishRelease::whereIn('status', ['queued', 'publishing', 'updating_cms'])->exists();
        $cmsActive = ReleaseJob::whereIn('soundfresh_verify_status', ['sending', 'rejecting'])->exists();
        if ($activeRunExists || $queuedJobsExist || $publishActive || $cmsActive) {
            $this->components->info('Automation masih berjalan, siklus otomatis dilewati.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($setting, $now): void {
            $run = AutomationRun::query()->create([
                'triggered_by' => null,
                'status' => AutomationRunStatus::Queued,
                'started_at' => $now,
                'summary_json' => ['draft_only' => true, 'automatic_upload' => true, 'awaiting_selection' => false, 'collection_pending' => true, 'automatic_run' => true],
            ]);

            CollectPendingSoundfreshReleases::dispatch((string) $run->id)->beforeCommit();
            $statusRun = AutomationRun::create(['status' => AutomationRunStatus::Queued,
                'summary_json' => ['purpose' => 'soundon_status_check', 'automatic_run' => true, 'phase' => 'queued']]);
            QueueSoundOnStatusChecks::dispatch(null, 'uploading', $statusRun->id)->beforeCommit();
            QueueAutomaticPublishReleases::dispatch((string) $run->id)->beforeCommit();
            $setting->update(['automatic_run_last_started_at' => $now]);
        });

        $this->components->info('Pengambilan rilisan, cek status, serta publish dan Upload Release otomatis diantrikan.');

        return self::SUCCESS;
    }

    private function withinActiveHours(Carbon $now, string $start, string $end): bool
    {
        $current = $now->format('H:i');
        $start = substr($start, 0, 5);
        $end = substr($end, 0, 5);

        if ($start === $end) {
            return true;
        }

        if ($start < $end) {
            return $current >= $start && $current <= $end;
        }

        return $current >= $start || $current <= $end;
    }
}
