<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Automation\PlaywrightClient;
use App\Services\Automation\ReadableReleaseError;
use ReflectionMethod;
use Tests\TestCase;

final class SoundOnErrorEvidenceTest extends TestCase
{
    public function test_soundon_messages_become_the_reason(): void
    {
        $message = 'Ringkasan. Detail teknis: SOUNDON_REQUIRED_FIELD_UNRESOLVED:Isian wajib || Pesan SoundOn: Contributors: Name is required | Genre: Required [screenshot:0a1b2c3d-0000-4000-8000-000000000000] Antrean dilanjutkan.';
        $explained = ReadableReleaseError::explain('SOUNDON_REQUIRED_FIELD_UNRESOLVED', $message);

        $this->assertSame('Pesan dari SoundOn: Contributors: Name is required | Genre: Required', $explained['reason']);
    }

    public function test_worker_screenshot_is_stored_and_marked(): void
    {
        $png = "\x89PNG\r\n\x1a\nfake";
        $method = new ReflectionMethod(PlaywrightClient::class, 'storeErrorScreenshot');
        $marker = $method->invoke(app(PlaywrightClient::class), base64_encode($png));

        $this->assertMatchesRegularExpression('/^ \[screenshot:([0-9a-f-]{36})\]$/', $marker);
        preg_match('/screenshot:([0-9a-f-]{36})/', $marker, $m);
        $path = storage_path('app/error-screenshots/'.$m[1].'.png');
        $this->assertFileExists($path);
        @unlink($path);
        $this->assertSame('', $method->invoke(app(PlaywrightClient::class), base64_encode('not a png')));
    }
}
