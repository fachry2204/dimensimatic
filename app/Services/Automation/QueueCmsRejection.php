<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Jobs\RejectSoundfreshRelease;
use App\Models\ReleaseJob;
use Illuminate\Support\Facades\DB;

final class QueueCmsRejection
{
    public function dispatch(ReleaseJob $release, bool $retryFailed = false): bool
    {
        return DB::transaction(function () use ($release, $retryFailed): bool {
            $job = ReleaseJob::query()->lockForUpdate()->find($release->id);
            if (! $job || $job->soundon_check_status !== 'detected'
                || $job->soundon_release_status !== 'not_approved'
                || $job->soundfresh_workflow_status !== 'uploading'
                || ($job->soundfresh_verify_status !== null
                    && ! ($retryFailed && $job->soundfresh_verify_status === 'failed'))) {
                return false;
            }
            $reason = trim((string) $job->soundon_rejection_reason);
            if ($reason === '') {
                $job->update(['soundfresh_verify_status' => 'failed',
                    'soundfresh_verify_error' => 'Alasan penolakan SoundOn belum terbaca. Periksa ulang status atau isi alasan melalui tombol Reject.']);
                return false;
            }
            $job->update(['soundfresh_verify_status' => 'rejecting', 'soundfresh_verify_error' => null]);
            RejectSoundfreshRelease::dispatch($job->id, self::message($job, $reason))->beforeCommit();
            return true;
        }, 3);
    }

    /** The aggregator's short reason, expanded into a clear message for the artist in the CMS. */
    public static function message(ReleaseJob $job, string $reason): string
    {
        $title = trim((string) $job->release_title);
        $artist = trim((string) $job->artist_name);
        $release = $title !== '' ? '"'.$title.'"'.($artist !== '' ? ' - '.$artist : '') : 'Rilisan ini';

        return $release.' ditolak pada tahap review distribusi ke platform musik digital.'
            ."

Alasan penolakan dari tim review:
".self::withoutAggregator($reason)
            ."

Mohon perbaiki bagian yang disebutkan di atas, lalu ajukan kembali rilisan ini. Pastikan juga judul, nama artis, genre, tanggal rilis, artwork (cover), dan file audio sudah sesuai dengan pedoman distribusi agar rilisan tidak ditolak kembali."
            ."

Jika ada pertanyaan, silakan hubungi tim support.";
    }

    /** The artist has no aggregator account, so advice that names SoundOn is dropped from the reason. */
    private static function withoutAggregator(string $reason): string
    {
        return implode("\n", array_map(function (string $line): string {
            $line = trim(preg_replace('/\s*\([^()]*SoundOn[^()]*\)/iu', '', $line) ?? $line);
            $kept = trim(implode(' ', array_filter(preg_split('/(?<=[.!?])\s+/u', $line) ?: [],
                fn (string $sentence): bool => ! preg_match('/SoundOn|^If you have permission/iu', $sentence))));

            // The only sentence is the reason itself: keep it and take out just the name.
            return $kept !== '' ? $kept : trim(preg_replace(
                ['/\b(hubungi|menghubungi|contact)\s+(?:dukungan\s+)?SoundOn/iu', '/\s*\b(?:(?:di|lewat|on|through|via|to)\s+)?SoundOn\b/iu'],
                ['$1 tim support', ''], $line) ?? $line);
        }, preg_split('/\R/u', trim($reason)) ?: []));
    }

    public function dispatchDetected(): void
    {
        ReleaseJob::query()->whereNull('soundfresh_verify_status')
            ->where('soundfresh_workflow_status', 'uploading')
            ->where('soundon_check_status', 'detected')
            ->where('soundon_release_status', 'not_approved')
            ->chunkById(100, function ($jobs): void {
                foreach ($jobs as $job) $this->dispatch($job);
            });
    }
}
