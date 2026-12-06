<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::table('story_characters', function(Blueprint $table) { $table->json('original')->nullable(); $table->json('sets')->nullable(); }); }
 public function down(): void { Schema::table('story_characters', fn(Blueprint $table) => $table->dropColumn(['original','sets'])); }
};
