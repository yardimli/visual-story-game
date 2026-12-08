<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = ['story_characters' => ['id' => false], 'video_generations' => ['id' => false, 'origin_job_id' => true, 'remote_id' => true], 'llm_requests' => ['request_key' => false], 'audio_generations' => ['request_key' => false], 'image_generations' => ['visual_id' => false, 'request_key' => false], 'scene_extractions' => ['visual_id' => false], 'container_plans' => ['visual_id' => false, 'area_id' => false]];
        foreach ($columns as $table => $fields) {
            foreach ($fields as $field => $nullable) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("ALTER TABLE {$table} ALTER COLUMN {$field} TYPE varchar(64) USING {$field}::text");
                } else {
                    Schema::table($table, fn (Blueprint $t) => $t->string($field, 64)->nullable($nullable)->change());
                }
            }
        }
    }

    // Named IDs cannot safely be narrowed back to native UUID columns.
    public function down(): void {}
};
