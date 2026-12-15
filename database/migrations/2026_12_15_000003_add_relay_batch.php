<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('video_generations', function (Blueprint $table) {
            $table->uuid('origin_batch_id')->nullable();
            $table->unsignedBigInteger('queued_micros')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('video_generations', fn (Blueprint $table) =>
            $table->dropColumn(['origin_batch_id', 'queued_micros']));
    }
};
