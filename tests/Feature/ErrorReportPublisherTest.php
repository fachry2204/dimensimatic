<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Automation\ErrorReportPublisher;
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

    public function test_report_link_opens_new_file_page_with_redacted_report(): void
    {
        config(['automation.error_report_repository' => 'fachry2204/dimensimatic']);
        $id = '11111111-2222-3333-4444-555555555555';

        $url = app(ErrorReportPublisher::class)->reportUrl($id, 'menyalakan', new RuntimeException('boom mail fachry@example.com'));

        $parts = parse_url($url);
        parse_str($parts['query'], $query);
        $this->assertSame('https://github.com/fachry2204/dimensimatic/new/main', $parts['scheme'].'://'.$parts['host'].$parts['path']);
        $this->assertSame('LaporanBUG/'.$id.'.md', $query['filename']);
        $this->assertStringContainsString($id, $query['value']);
        $this->assertStringContainsString('boom', $query['value']);
        $this->assertStringNotContainsString('fachry@example.com', $query['value']);
    }
}
