<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void { Schema::table('story_characters',function(Blueprint $table){$table->string('speech_model')->nullable();$table->string('speech_voice',200)->nullable();}); }
 public function down():void { Schema::table('story_characters',fn(Blueprint $table)=>$table->dropColumn(['speech_model','speech_voice'])); }
};
