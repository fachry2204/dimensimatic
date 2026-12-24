<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publish_releases', function (Blueprint $table): void {
            // The submitted SoundOn release link, kept for searching after the draft link is removed.
            $table->text('soundon_release_url')->nullable()->after('draft_url');
        });
    }

    public function down(): void
    {
        Schema::table('publish_releases', function (Blueprint $table): void {
            $table->dropColumn('soundon_release_url');
        });
    }
};
