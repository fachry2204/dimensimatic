<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class CleanupErrorScreenshots extends Command
{
    protected $signature = 'automation:cleanup-error-screenshots {--days=14 : Hapus screenshot yang lebih tua dari jumlah hari ini}';

    protected $description = 'Hapus screenshot error pengambilan yang sudah lama.';

    public function handle(): int
    {
        $directory = storage_path('app/error-screenshots');
        if (! is_dir($directory)) {
            return self::SUCCESS;
        }

        $cutoff = now()->subDays(max(1, (int) $this->option('days')))->getTimestamp();
        $deleted = 0;
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.png') ?: [] as $file) {
            // Only delete files the desktop host names with a diagnostic UUID.
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.png$/', basename($file)) !== 1) {
                continue;
            }
            if (filemtime($file) < $cutoff && @unlink($file)) {
                $deleted++;
            }
        }

        $this->info("Screenshot error dihapus: {$deleted}");

        return self::SUCCESS;
    }
}
