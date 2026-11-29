<?php

namespace App\Actions\Automation;

use App\Jobs\PublishSoundOnRelease;
use App\Models\PublishRelease;
use Illuminate\Support\Facades\DB;

final class QueuePublishReleases
{
    /** @return array<int, string> IDs actually claimed for this batch. */
    public function handle(array $ids, bool $retryFailed = false): array
    {
        return DB::transaction(function () use ($ids, $retryFailed): array {
            $queued = [];
            foreach (array_unique($ids) as $id) {
                $item = PublishRelease::lockForUpdate()->find($id);
                if (! $item || !in_array($item->status, $retryFailed ? ['draft', 'failed'] : ['draft'], true)
                    || ! $item->cms_release_url) continue;
                $item->update(['status' => 'queued', 'error' => null, 'progress_attempt' => null,
                    'progress_percent' => $item->soundon_published_at ? 85 : 1,
                    'progress_message' => $item->soundon_published_at ? 'Menunggu antrean untuk melanjutkan CMS' : 'Menunggu antrean publish otomatis']);
                PublishSoundOnRelease::dispatch($item->id)->beforeCommit();
                $queued[] = $item->id;
            }
            return $queued;
        }, 3);
    }
}
