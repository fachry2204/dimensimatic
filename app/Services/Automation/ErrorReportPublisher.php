<?php

namespace App\Services\Automation;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/** Uploads a redacted collection-failure report to LaporanBUG/ in the private GitHub repository. */
class ErrorReportPublisher
{
    /** Uses the GitHub CLI login already stored on this PC, so no token is kept in .env or the installer. */
    public function publish(string $diagnosticId, string $stage, Throwable $error): bool
    {
        $report = [
            'diagnostic_id' => $diagnosticId,
            'stage' => $stage,
            'app_version' => (string) config('automation.app_version'),
            'os' => PHP_OS_FAMILY.' '.php_uname('r'),
            'exception' => $error::class,
            'message' => $error->getMessage(),
            'trace' => $this->redact(mb_substr($error->getTraceAsString(), 0, 6000)),
            'log_tail' => $this->redact(implode("\n", $this->logTail(150))),
            'created_at' => now()->toIso8601String(),
        ];
        $report['message'] = $this->redact($report['message']);

        $body = json_encode([
            'message' => 'Laporan error '.$diagnosticId,
            'content' => base64_encode(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ], JSON_THROW_ON_ERROR);

        try {
            $process = new Process([
                (string) config('automation.error_report_gh'), 'api', '--method', 'PUT',
                'repos/'.config('automation.error_report_repository').'/contents/LaporanBUG/'.$diagnosticId.'.json', '--input', '-',
            ]);
            $process->setInput($body)->setTimeout(20)->run();
        } catch (Throwable $uploadError) {
            Log::warning('error_report_upload_failed', ['diagnostic_id' => $diagnosticId, 'message' => $uploadError->getMessage()]);

            return false;
        }

        if (! $process->isSuccessful()) {
            Log::warning('error_report_upload_rejected', ['diagnostic_id' => $diagnosticId, 'error' => trim($process->getErrorOutput())]);
        }

        return $process->isSuccessful();
    }

    /** Hides Windows user names, e-mail addresses and secret values before anything leaves the PC. */
    public function redact(string $text): string
    {
        $text = preg_replace('#([A-Za-z]:[\\\\/]+Users[\\\\/]+)[^\\\\/\s"]+#i', '$1<redacted>', $text) ?? $text;
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '<email>', $text) ?? $text;
        // Bearer comes first so the key-value rule below does not stop at the word "Bearer".
        $text = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer <redacted>', $text) ?? $text;

        return preg_replace('/(password|passwd|secret|token|api[_-]?key|authorization)(["\']?\s*[:=]\s*["\']?)[^\s"\',}]+/i', '$1$2<redacted>', $text) ?? $text;
    }

    /** @return list<string> */
    private function logTail(int $lines): array
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            return [];
        }

        return array_slice(file($path, FILE_IGNORE_NEW_LINES) ?: [], -$lines);
    }
}
