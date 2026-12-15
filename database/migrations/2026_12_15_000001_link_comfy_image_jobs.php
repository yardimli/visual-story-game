<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('video_generations', fn (Blueprint $table) =>
            $table->foreignId('image_generation_id')->nullable()->constrained()->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::table('video_generations', fn (Blueprint $table) =>
            $table->dropConstrainedForeignId('image_generation_id'));
    }
};
