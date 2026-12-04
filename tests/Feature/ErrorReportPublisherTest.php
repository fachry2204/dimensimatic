<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Automation\ErrorReportPublisher;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class ErrorReportPublisherTest extends TestCase
{
    public function test_redaction_hides_windows_user_email_and_secret_values(): void
    {
        $text = 'Path C:\Users\server01\AppData\x, mail fachry@example.com, password=abc123, Authorization: Bearer ghp_secret123';

        $redacted = app(ErrorReportPublisher::class)->redact($text);

        $this->assertStringContainsString('C:\Users\<redacted>\AppData', $redacted);
        $this->assertStringContainsString('<email>', $redacted);
        $this->assertStringNotContainsString('abc123', $redacted);
        $this->assertStringNotContainsString('ghp_secret123', $redacted);
    }

    public function test_no_upload_without_token(): void
    {
        Http::fake();
        config(['automation.error_report_token' => null]);

        $sent = app(ErrorReportPublisher::class)->publish('11111111-2222-3333-4444-555555555555', 'menyalakan', new RuntimeException('boom'));

        $this->assertFalse($sent);
        Http::assertNothingSent();
    }

    public function test_uploads_report_into_laporan_bug_folder(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['content' => ['path' => 'LaporanBUG/x.json']], 201)]);
        config(['automation.error_report_token' => 'test-token', 'automation.error_report_repository' => 'fachry2204/dimensimatic']);
        $id = '11111111-2222-3333-4444-555555555555';

        $sent = app(ErrorReportPublisher::class)->publish($id, 'menyalakan', new RuntimeException('boom'));

        $this->assertTrue($sent);
        Http::assertSent(function ($request) use ($id) {
            $content = json_decode(base64_decode($request['content']), true);

            return $request->method() === 'PUT'
                && str_ends_with($request->url(), '/repos/fachry2204/dimensimatic/contents/LaporanBUG/'.$id.'.json')
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $content['diagnostic_id'] === $id
                && $content['message'] === 'boom';
        });
    }
}
