<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('assets', function (Blueprint $table) {
        $table->text('caption')->nullable();
        $table->string('caption_model', 200)->nullable();
    }); }
    public function down(): void { Schema::table('assets', fn (Blueprint $table) => $table->dropColumn(['caption', 'caption_model'])); }
};
