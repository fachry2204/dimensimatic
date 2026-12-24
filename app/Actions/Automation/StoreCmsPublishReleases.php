<?php

namespace App\Actions\Automation;

use App\Models\PublishRelease;
use App\Models\ReleaseJob;
use App\Models\SoundOnLink;

final class StoreCmsPublishReleases
{
    /** @return array<int, string> */
    public function handle(array $releases): array
    {
        $normalize = static fn (string $text): string => mb_strtolower(preg_replace('/\s+/u', ' ', trim($text)));
        $keyFor = static fn (array $release): string => $normalize((string) ($release['title'] ?? '')).'|'.$normalize((string) ($release['primary_artist'] ?? ''));
        $pairs = array_count_values(array_map($keyFor, $releases));
        $ids = [];
        foreach ($releases as $release) {
            $cmsId = (string) ($release['release_id'] ?? '');
            if ($cmsId === '' || empty($release['detail_url'])) continue;
            $item = PublishRelease::where('cms_release_id', $cmsId)->orderByRaw('soundon_published_at IS NULL')->first()
                ?? new PublishRelease(['draft_id' => 'cms-'.$cmsId, 'draft_url' => 'https://www.soundon.global/library/list']);
            if (! in_array($item->status, ['queued', 'publishing', 'updating_cms', 'success'], true)) {
                $item->fill(['title' => $release['title'], 'artist' => $release['primary_artist'],
                    'cms_release_id' => $cmsId, 'cms_release_url' => $release['detail_url'], 'collected_at' => now()]);
                if ($pairs[$keyFor($release)] > 1 || trim($item->artist) === '' || trim($item->title) === '') {
                    $item->status = 'blocked';
                    $item->error = 'Judul dan artis CMS kosong atau memiliki pasangan ganda. Periksa metadata sebelum publish.';
                } elseif (! $item->exists || in_array($item->status, ['unavailable', 'blocked'], true)) {
                    $item->status = 'draft';
                    $item->error = null;
                }
                $item->draft_id = 'cms-'.$cmsId;
                // Keep the exact SoundOn draft link saved after upload, so it can be opened directly.
                $saved = SoundOnLink::where('cms_release_id', $cmsId)->first();
                $draftLink = $saved?->draft_url ?: $saved?->release_url
                    ?: ReleaseJob::query()->where('soundfresh_release_id', $cmsId)->whereNotNull('soundon_draft_url')->value('soundon_draft_url');
                if (filled($draftLink)) $item->draft_url = $draftLink;
                $item->save();
            }
            $ids[] = $item->id;
        }
        return array_values(array_unique($ids));
    }
}
