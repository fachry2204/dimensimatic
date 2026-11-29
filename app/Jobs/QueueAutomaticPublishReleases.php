<?php

namespace App\Jobs;

use App\Actions\Automation\StoreCmsPublishReleases;
use App\Enums\Platform;
use App\Models\{AutomationRun, PublishRelease};
use App\Services\Automation\{PlaywrightClient, SessionManager};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class QueueAutomaticPublishReleases implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 2700;

    public function __construct(public readonly string $automationRunId)
    {
        $this->onQueue('release-automation');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('automatic-publish-'.$this->automationRunId))->dontRelease()->expireAfter(3300)];
    }

    public function handle(PlaywrightClient $worker, SessionManager $sessions, StoreCmsPublishReleases $store): void
    {
        $run = AutomationRun::find($this->automationRunId);
        if (! $run || $run->stop_requested_at || in_array($run->status->value, ['stopped', 'cancelled', 'paused'], true)
            || data_get($run->summary_json, 'automatic_publish_collection_finished')) return;
        try {
            $account = $sessions->ensure(Platform::Soundfresh);
            if ($account->status !== 'active') throw new RuntimeException('Login CMS diperlukan untuk publish otomatis.');
            $releases = $worker->underReview(null, $account->session_state_encrypted);
            DB::transaction(function () use ($store, $releases): void {
                $run = AutomationRun::lockForUpdate()->find($this->automationRunId);
                if (! $run || $run->stop_requested_at || in_array($run->status->value, ['stopped', 'cancelled', 'paused'], true)
                    || data_get($run->summary_json, 'automatic_publish_collection_finished')) return;
                $ids = $store->handle($releases);
                $queued = [];
                foreach ($ids as $id) {
                    $item = PublishRelease::lockForUpdate()->find($id);
                    // Failed/blocked releases need operator review; never blindly retry Submit on a schedule.
                    if (! $item || $item->status !== 'draft' || ! $item->cms_release_url) continue;
                    $item->update(['status' => 'queued', 'error' => null, 'progress_attempt' => null,
                        'progress_percent' => $item->soundon_published_at ? 85 : 1, 'progress_message' => 'Menunggu antrean publish otomatis']);
                    PublishSoundOnRelease::dispatch($id)->beforeCommit();
                    $queued[] = $id;
                }
                $run->update(['summary_json' => [...($run->summary_json ?? []),
                    'automatic_publish_ids' => $queued, 'automatic_publish_collected' => count($ids),
                    'automatic_publish_item_ids' => $ids,
                    'automatic_publish_skipped' => count($ids) - count($queued), 'automatic_publish_collection_finished' => true]]);
            }, 3);
        } catch (Throwable $error) {
            $this->failed($error);
            report($error);
        }
    }

    public function failed(?Throwable $error): void
    {
        DB::transaction(function () use ($error): void {
            $run = AutomationRun::lockForUpdate()->find($this->automationRunId);
            if ($run) $run->update(['summary_json' => [...($run->summary_json ?? []),
                'automatic_publish_ids' => [], 'automatic_publish_item_ids' => [],
                'automatic_publish_error' => $error?->getMessage() ?? 'Worker publish otomatis terhenti.']]);
        });
    }
}
