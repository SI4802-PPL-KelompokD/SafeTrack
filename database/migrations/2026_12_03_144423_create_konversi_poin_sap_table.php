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
        $rekapTable = Schema::hasTable('history_sap') ? 'history_sap' : 'sap_monthly_summaries';

        Schema::create('konversi_poin_sap', function (Blueprint $table) use ($rekapTable): void {
            $table->id();
            $table->foreignId('rekap_sap_id')->constrained($rekapTable)->cascadeOnDelete();
            $table->foreignId('aturan_konversi_id')->constrained('aturan_konversi_poin')->restrictOnDelete();
            $table->integer('poin_saat_konversi');
            $table->integer('ambang_saat_konversi');
            $table->string('keterangan', 100);
            $table->timestamp('dikonversi_at')->useCurrent();
            $table->timestamps();

            $table->unique(['rekap_sap_id', 'aturan_konversi_id'], 'konversi_poin_sap_rekap_aturan_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('konversi_poin_sap');
    }
};
