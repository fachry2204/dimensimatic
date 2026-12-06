<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClearWorkingData extends Command
{
    protected $signature = 'automation:clear-working-data';

    protected $description = 'Kosongkan data kerja Pengambilan rilisan, Cek status rilis, dan Submit rilis saat aplikasi dibuka.';

    /** Accounts, sessions, settings, mappings, users and soundon_links are never touched. */
    public function handle(): int
    {
        DB::transaction(function (): void {
            foreach (['automation_artifacts', 'automation_events', 'release_assets', 'release_jobs', 'automation_runs', 'publish_releases', 'failed_jobs'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            if (Schema::hasTable('jobs')) {
                DB::table('jobs')->whereIn('queue', ['release-automation', 'cms-verification', 'status-checks', 'default'])->delete();
            }
        });
        $this->info('Data kerja dikosongkan.');

        return self::SUCCESS;
    }
}
