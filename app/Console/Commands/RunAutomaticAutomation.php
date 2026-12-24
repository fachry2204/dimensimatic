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

    protected $description = 'Collect Pending, submit Under Review, then check release status on the configured schedule.';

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
            return $this->report('Otomatis berjalan nonaktif.');
        }

        // Every running job keeps its row in the jobs table, so a run or release that still says
        // "running" without one is a leftover and must not block the schedule forever.
        $recent = now()->subMinutes(2);
        if (AutomationRun::where('status', AutomationRunStatus::Paused)->exists()) {
            return $this->report('Menunggu: ada proses yang dijeda. Lanjutkan atau hentikan proses itu di Dashboard.');
        }
        if (DB::table('jobs')->whereIn('queue', ['release-automation', 'status-checks', 'cms-verification', 'identifier-updates'])->exists()
            || AutomationRun::whereIn('status', [AutomationRunStatus::Queued, AutomationRunStatus::Running])->where('updated_at', '>', $recent)->exists()
            || PublishRelease::whereIn('status', ['queued', 'publishing', 'updating_cms'])->where('updated_at', '>', $recent)->exists()
            || ReleaseJob::whereIn('soundfresh_verify_status', ['sending', 'rejecting'])->where('updated_at', '>', $recent)->exists()) {
            return $this->report('Menunggu pekerjaan yang masih berjalan selesai. Jika tidak bergerak, periksa worker di Dashboard.');
        }

        $now = now();
        $lastRun = $setting->automatic_run_last_started_at;
        // One cycle runs in order: collect Pending, submit Under Review, then check status.
        $cycle = $lastRun ? AutomationRun::whereNotNull('summary_json->automatic_stage')
            ->where('started_at', '>=', $lastRun)->latest('started_at')->first() : null;
        if ($cycle && ! in_array($cycle->status, [AutomationRunStatus::Stopped, AutomationRunStatus::Cancelled], true)) {
            $stage = $cycle->summary_json['automatic_stage'];
            if ($stage === 'collect') {
                DB::transaction(function () use ($cycle): void {
                    $cycle->update(['summary_json' => [...$cycle->summary_json, 'automatic_stage' => 'publish']]);
                    QueueAutomaticPublishReleases::dispatch((string) $cycle->id)->beforeCommit();
                });

                return $this->report('Tahap 2 dari 3: submit rilisan Under Review.');
            }
            if ($stage === 'publish') {
                DB::transaction(function () use ($cycle): void {
                    $cycle->update(['summary_json' => [...$cycle->summary_json, 'automatic_stage' => 'status']]);
                    $statusRun = AutomationRun::create(['status' => AutomationRunStatus::Queued,
                        'summary_json' => ['purpose' => 'soundon_status_check', 'automatic_run' => true, 'phase' => 'queued']]);
                    QueueSoundOnStatusChecks::dispatch(null, 'uploading', $statusRun->id)->beforeCommit();
                });

                return $this->report('Tahap 3 dari 3: cek status rilisan.');
            }
        }

        if (! $this->withinActiveHours($now->copy()->timezone(config('automation.release_timezone')), (string) $setting->automatic_run_start_time, (string) $setting->automatic_run_end_time)) {
            return $this->report('Di luar jam kerja. Siklus berikutnya mulai pukul '.substr((string) $setting->automatic_run_start_time, 0, 5).'.');
        }
        if ($lastRun && $lastRun->diffInMinutes($now) < $setting->automatic_run_interval_minutes) {
            $next = $lastRun->copy()->addMinutes($setting->automatic_run_interval_minutes)->timezone(config('automation.release_timezone'));

            return $this->report('Siklus terakhir selesai. Siklus berikutnya sekitar pukul '.$next->format('H:i').'.');
        }

        DB::transaction(function () use ($setting, $now): void {
            $run = AutomationRun::query()->create([
                'triggered_by' => null,
                'status' => AutomationRunStatus::Queued,
                'started_at' => $now,
                'summary_json' => ['draft_only' => true, 'automatic_upload' => true, 'awaiting_selection' => false, 'collection_pending' => true, 'automatic_run' => true, 'automatic_stage' => 'collect'],
            ]);
            CollectPendingSoundfreshReleases::dispatch((string) $run->id)->beforeCommit();
            $setting->update(['automatic_run_last_started_at' => $now]);
        });

        return $this->report('Tahap 1 dari 3: mengambil rilisan pending.');
    }

    /** Pengaturan Platform shows this, so a skipped cycle always has a visible reason. */
    private function report(string $message): int
    {
        Cache::put('automatic-run-status', ['message' => $message, 'at' => now()->timestamp], now()->addDay());
        $this->components->info($message);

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
