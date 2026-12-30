<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Survives the cleanup of working data at app start; removed once the release is released in the CMS.
        Schema::create('soundon_links', function (Blueprint $table): void {
            $table->id();
            $table->string('cms_release_id')->unique();
            $table->text('draft_url')->nullable();
            $table->text('release_url')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('soundon_links');
    }
};
