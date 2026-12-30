<?php

namespace App\Services\Automation;

use Throwable;

/**
 * Builds a link that opens GitHub's "new file" page in the browser with a redacted report prefilled.
 * Nothing is uploaded automatically: the operator reviews the text and commits it with their own GitHub login.
 */
class ErrorReportPublisher
{
    public function reportUrl(string $diagnosticId, string $stage, Throwable $error): string
    {
        $body = implode("\n", [
            '# Laporan error '.$diagnosticId,
            '',
            '- Tahap: '.$stage,
            '- Versi aplikasi: '.config('automation.app_version'),
            '- Sistem: '.PHP_OS_FAMILY.' '.php_uname('r'),
            '- Waktu: '.now()->toIso8601String(),
            '- Exception: '.$error::class,
            '- Pesan: '.$error->getMessage(),
            '',
            '## Stack trace',
            '```',
            mb_substr($error->getTraceAsString(), 0, 1500),
            '```',
            '',
            '## Log terakhir',
            '```',
            implode("\n", array_slice($this->logTail(), -40)),
            '```',
        ]);

        // Short enough for a browser URL; the redaction is applied to the whole text first.
        $body = $this->redact(mb_substr($body, 0, 4000));

        return 'https://github.com/'.config('automation.error_report_repository').'/new/main?filename='
            .rawurlencode('LaporanBUG/'.$diagnosticId.'.md').'&value='.rawurlencode($body);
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
    private function logTail(): array
    {
        $path = storage_path('logs/laravel.log');
        if (! is_file($path)) {
            return [];
        }

        return file($path, FILE_IGNORE_NEW_LINES) ?: [];
    }
}
