<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('named_id_counters', function (Blueprint $t) {
            $t->string('prefix', 20)->primary();
            $t->unsignedBigInteger('highest_number')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('named_id_counters');
    }
};
