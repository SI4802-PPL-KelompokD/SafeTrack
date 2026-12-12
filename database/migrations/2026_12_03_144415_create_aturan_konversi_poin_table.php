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
        Schema::create('aturan_konversi_poin', function (Blueprint $table): void {
            $table->id();
            $table->enum('kategori', ['NON_HSE', 'HSE']);
            $table->integer('ambang_poin');
            $table->string('nama_reward', 100)->nullable();
            $table->boolean('aktif')->default(true);
            $table->timestamps();

            $table->index(['kategori', 'aktif', 'ambang_poin'], 'aturan_konversi_kategori_aktif_ambang_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('aturan_konversi_poin');
    }
};
