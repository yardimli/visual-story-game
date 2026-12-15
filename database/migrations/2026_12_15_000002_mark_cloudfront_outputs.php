<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('video_generations', fn (Blueprint $table) =>
            $table->boolean('output_via_cloudfront')->default(false));
    }

    public function down(): void
    {
        Schema::table('video_generations', fn (Blueprint $table) =>
            $table->dropColumn('output_via_cloudfront'));
    }
};
