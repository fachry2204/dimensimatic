<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The SoundOn draft link and submitted release link of one CMS release, kept until the CMS shows it as released. */
final class SoundOnLink extends Model
{
    protected $table = 'soundon_links';

    protected $guarded = [];

    /** @param array{draft_url?: ?string, release_url?: ?string} $links Only non-empty values are stored. */
    public static function remember(?string $cmsReleaseId, array $links): void
    {
        $links = array_filter($links, fn ($value): bool => filled($value));
        if (blank($cmsReleaseId) || $links === []) {
            return;
        }
        static::updateOrCreate(['cms_release_id' => $cmsReleaseId], $links);
    }

    public static function forgetRelease(?string $cmsReleaseId): void
    {
        if (filled($cmsReleaseId)) {
            static::where('cms_release_id', $cmsReleaseId)->delete();
        }
    }
}
