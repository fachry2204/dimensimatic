<?php

namespace App\Livewire\Automation;

use App\Enums\Platform;
use App\Actions\Automation\QueuePublishReleases;
use App\Models\PublishRelease;
use App\Services\Automation\PlaywrightClient;
use App\Services\Automation\SessionManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

final class SoundOnReviews extends Component
{
    public array $selectedIds = [];

    public ?string $message = null;

    #[Locked]
    public array $publishBatchIds = [];

    #[Locked]
    public array $automaticPublishItemIds = [];

    #[Locked]
    public ?string $automaticPublishRunId = null;

    #[Locked]
    public ?string $automaticPublishError = null;

    #[Locked]
    public ?string $collectionId = null;

    public string $collectionStatus = 'idle';

    public int $collectedDrafts = 0;

    public ?int $totalDrafts = null;

    public int $collectionPage = 0;

    public string $collectionMessage = '';

    #[Locked]
    public bool $showDrafts = true;

    public function mount(): void
    {
        $this->publishBatchIds = Cache::get('publish-batch:'.auth()->id(), []);
        $this->refreshAutomaticBatch();
        $this->showDrafts = ! Cache::get('draft-table-hidden:'.auth()->id(), false);
        $this->collectionId = Cache::get('draft-collection:'.auth()->id());
        if ($this->collectionId) {
            $this->collectionStatus = 'running';
        }
    }

    public function startCollection(SessionManager $sessions, PlaywrightClient $worker): void
    {
        if ($this->collectionId) {
            return;
        }
        $this->showDrafts = false;
        $this->selectedIds = [];
        Cache::put('draft-table-hidden:'.auth()->id(), true, now()->addDay());
        try {
            $account = $sessions->ensure(Platform::Soundfresh);
            if ($account->status !== 'active') {
                throw new \RuntimeException('Login CMS diperlukan di Pengaturan Platform.');
            }
            $id = (string) Str::uuid();
            $worker->startCmsCollection($id, $account->session_state_encrypted);
            $this->collectionId = $id;
            Cache::put('draft-collection:'.auth()->id(), $id, now()->addHour());
            $this->collectionStatus = 'queued';
            $this->selectedIds = [];
            $this->collectedDrafts = 0;
            $this->totalDrafts = null;
            $this->collectionPage = 0;
            $this->collectionMessage = 'Membuka CMS dan membaca seluruh Under Review...';
            $this->message = null;
        } catch (Throwable $error) {
            $this->message = 'Gagal memulai pengambilan: '.$error->getMessage();
        }
    }

    public function pollCollection(SessionManager $sessions, PlaywrightClient $worker): void
    {
        $this->refreshAutomaticBatch();
        $this->pollPublishProgress($worker);
        if (! $this->collectionId) {
            return;
        }
        try {
            $result = $worker->cmsCollectionStatus($this->collectionId);
            $this->collectionStatus = (string) ($result['status'] ?? 'running');
            $this->collectedDrafts = (int) ($result['collected'] ?? 0);
            $this->totalDrafts = isset($result['total']) ? (int) $result['total'] : null;
            $this->collectionPage = (int) ($result['page'] ?? 0);
            $this->collectionMessage = (string) ($result['message'] ?? 'Mengambil draft');
            if ($this->collectionStatus === 'failed') {
                throw new \RuntimeException((string) ($result['error'] ?? 'Pengambilan draft gagal'));
            }
            if ($this->collectionStatus !== 'completed') {
                return;
            }
            $this->storeCmsReleases((array) ($result['items'] ?? []));
            $this->clearCollection();
        } catch (Throwable $error) {
            report($error);
            $this->collectionStatus = 'failed';
            $this->message = 'Gagal mengambil seluruh draft: '.$error->getMessage();
            $this->clearCollection();
        }
    }

    private function clearCollection(): void
    {
        $this->collectionId = null;
        Cache::forget('draft-collection:'.auth()->id());
    }

    private function refreshAutomaticBatch(): void
    {
        $run = \App\Models\AutomationRun::where('summary_json->automatic_run', true)
            ->whereNotNull('summary_json->automatic_publish_ids')->latest()->first();
        if (! $run || $run->id === $this->automaticPublishRunId) return;
        $this->automaticPublishRunId = $run->id;
        $this->automaticPublishError = data_get($run->summary_json, 'automatic_publish_error');
        $this->automaticPublishItemIds = (array) data_get($run->summary_json, 'automatic_publish_item_ids', []);
        $this->publishBatchIds = array_values(array_unique([
            ...$this->publishBatchIds, ...(array) data_get($run->summary_json, 'automatic_publish_ids', []),
        ]));
    }

    public function fetchDrafts(SessionManager $sessions, PlaywrightClient $worker): void
    {
        try {
            $cms = $sessions->ensure(Platform::Soundfresh);
            if ($cms->status !== 'active') {
                throw new \RuntimeException('Login CMS diperlukan.');
            }
            $this->storeCmsReleases($worker->underReview(null, $cms->session_state_encrypted));
        } catch (Throwable $error) {
            report($error);
            $this->message = 'Gagal mengambil draft: '.$error->getMessage();
        }
    }

    private function storeCmsReleases(array $releases): void
    {
        $hasActiveBatch = $this->hasActivePublishBatch();
        [$ids, $queued] = DB::transaction(function () use ($releases): array {
            $ids = app(\App\Actions\Automation\StoreCmsPublishReleases::class)->handle($releases);
            return [$ids, app(QueuePublishReleases::class)->handle($ids)];
        }, 3);
        $this->rememberPublishBatch($queued, $hasActiveBatch);
        $this->selectedIds = [];
        Cache::forever('draft-table-snapshot:'.auth()->id(), array_values(array_filter($ids)));
        $this->showDrafts = true;
        Cache::forget('draft-table-hidden:'.auth()->id());
        $this->collectionStatus = 'completed';
        $this->collectedDrafts = count(array_filter($ids));
        $this->totalDrafts = count($releases);
        $this->message = count($ids).' rilisan Under Review CMS berhasil diambil. '.count($queued).' rilisan langsung diantrikan untuk publish Aggregator dan Upload Release CMS. '.(count($ids) - count($queued)).' dilewati karena sudah diproses, sedang berjalan, atau memerlukan pemeriksaan.';
    }

    public function toggleAll(): void
    {
        if (! $this->showDrafts) {
            $this->selectedIds = [];

            return;
        }
        $ids = $this->visibleDraftQuery()->whereIn('status', ['draft', 'failed'])->whereNotNull('cms_release_url')->pluck('id')->all();
        $this->selectedIds = count($ids) > 0 && count(array_intersect($ids, $this->selectedIds)) === count($ids) ? [] : $ids;
    }

    public function publishSelected(): void
    {
        if (! $this->showDrafts) {
            $this->selectedIds = [];
            $this->message = 'Selesaikan pengambilan daftar baru sebelum memilih rilisan.';

            return;
        }
        $hasActiveBatch = $this->hasActivePublishBatch();
        $visibleIds = $this->visibleDraftQuery()->whereIn('id', $this->selectedIds)->pluck('id')->all();
        $queuedIds = app(QueuePublishReleases::class)->handle($visibleIds, true);
        $this->selectedIds = [];
        $this->rememberPublishBatch($queuedIds, $hasActiveBatch);
        $this->message = count($queuedIds).' rilisan diantrikan. Setelah Aggregator berhasil, status CMS diubah melalui Upload Release.';
    }

    private function hasActivePublishBatch(): bool
    {
        return PublishRelease::query()->whereIn('id', $this->publishBatchIds)
            ->whereIn('status', ['queued', 'publishing', 'updating_cms'])->exists();
    }

    private function rememberPublishBatch(array $queuedIds, bool $hasActiveBatch): void
    {
        if ($queuedIds !== [] || !$hasActiveBatch) {
            $this->publishBatchIds = array_values(array_unique([...($hasActiveBatch ? $this->publishBatchIds : []), ...$queuedIds]));
        }
        Cache::put('publish-batch:'.auth()->id(), $this->publishBatchIds, now()->addDays(7));
    }

    private function pollPublishProgress(PlaywrightClient $worker): void
    {
        $items = $this->visibleDraftQuery()->where('status', 'publishing')->whereNotNull('progress_attempt')->get();
        if ($items->isEmpty()) return;
        try {
            $snapshots = $worker->publishProgress($items->pluck('progress_attempt')->all());
            foreach ($items as $item) {
                $snapshot = $snapshots[$item->progress_attempt] ?? null;
                if (is_array($snapshot)) $item->syncWorkerProgress($snapshot, $item->progress_attempt);
            }
        } catch (Throwable) {
            // Keep the last saved progress during a transient worker outage.
        }
    }

    private function visibleDraftQuery(): Builder
    {
        $query = PublishRelease::query();
        $ids = Cache::get('draft-table-snapshot:'.auth()->id());
        if (is_array($ids)) {
            $query->whereIn('id', array_values(array_unique([...$ids, ...$this->automaticPublishItemIds])));
        }

        return $query;
    }

    public function render()
    {
        $batch = PublishRelease::query()->whereIn('id', $this->publishBatchIds)->get();
        $publishSucceeded = $batch->filter(fn ($item) => $item->status === 'success' && $item->soundon_published_at && $item->cms_uploaded_at)->count();
        $publishFailed = $batch->where('status', 'failed')->count();
        $publishComplete = $batch->isNotEmpty() && $batch->count() === count($this->publishBatchIds)
            && $publishSucceeded + $publishFailed === $batch->count();
        return view('livewire.automation.soundfresh-reviews', [
            'items' => $this->showDrafts ? $this->visibleDraftQuery()->latest()->get() : collect(),
            'publishComplete' => $publishComplete, 'publishSucceeded' => $publishSucceeded, 'publishFailed' => $publishFailed,
        ])->layout('components.layouts.app');
    }
}
