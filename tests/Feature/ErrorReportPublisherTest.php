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

    public function test_missing_gh_cli_returns_false_without_breaking_the_failure_path(): void
    {
        config(['automation.error_report_gh' => base_path('does-not-exist/gh.exe')]);

        $sent = app(ErrorReportPublisher::class)->publish('11111111-2222-3333-4444-555555555555', 'menyalakan', new RuntimeException('boom'));

        $this->assertFalse($sent);
    }

    public function test_pipes_report_to_gh_api_put_into_laporan_bug_folder(): void
    {
        // Stand-in for gh: records its arguments and stdin, then succeeds.
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gh-fake-'.bin2hex(random_bytes(4));
        mkdir($directory);
        $script = $directory.DIRECTORY_SEPARATOR.'gh.cmd';
        file_put_contents($script, "@echo off\r\necho %* > \"{$directory}\\args.txt\"\r\nmore > \"{$directory}\\body.json\"\r\n");
        config(['automation.error_report_gh' => $script, 'automation.error_report_repository' => 'fachry2204/dimensimatic']);
        $id = '11111111-2222-3333-4444-555555555555';

        try {
            $sent = app(ErrorReportPublisher::class)->publish($id, 'menyalakan', new RuntimeException('boom'));

            $this->assertTrue($sent);
            $this->assertStringContainsString('repos/fachry2204/dimensimatic/contents/LaporanBUG/'.$id.'.json', (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'args.txt'));
            $body = json_decode((string) file_get_contents($directory.DIRECTORY_SEPARATOR.'body.json'), true);
            $report = json_decode(base64_decode($body['content']), true);
            $this->assertSame($id, $report['diagnostic_id']);
            $this->assertSame('boom', $report['message']);
        } finally {
            array_map('unlink', glob($directory.DIRECTORY_SEPARATOR.'*') ?: []);
            rmdir($directory);
        }
    }
}
