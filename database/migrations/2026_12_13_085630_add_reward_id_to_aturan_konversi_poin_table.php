<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('aturan_konversi_poin', function (Blueprint $table) {
            $table->foreignId('reward_id')->nullable();
            $table->unique('reward_id');
            $table->foreign('reward_id')->references('id')->on('rewards')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('aturan_konversi_poin', function (Blueprint $table) {
            $table->dropForeign(['reward_id']);
            $table->dropUnique(['reward_id']);
            $table->dropColumn('reward_id');
        });
    }
};
