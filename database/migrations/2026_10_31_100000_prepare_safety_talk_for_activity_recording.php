<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PBI-20 / PBI-21 — Safety Talk sebagai kegiatan yang dicatat karyawan lalu diverifikasi HSE.
 *
 * Tabel `safety_talk` (hasil rename ERD) sudah punya: created_by, department_id, topic, content,
 * held_at, status (draft/published/archived), published_at, verified_by, verified_at.
 * Migrasi ini HANYA menambah kolom yang belum ada, tanpa mengubah enum status:
 *
 *   status = draft                    -> "Belum Diverifikasi"
 *   status = published / verified_at  -> "Terverifikasi"   (sama dengan aturan SapCalculationService)
 *   deleted_at terisi                 -> "Arsip" (status asli dipertahankan agar bisa dipulihkan)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('safety_talk', function (Blueprint $table) {
            $table->unsignedSmallInteger('participants_count')->default(0)->after('held_at');
            $table->text('verification_note')->nullable()->after('verified_at');
            $table->foreignId('deleted_by')->nullable()->after('verification_note')
                ->constrained('users')->restrictOnDelete();
            $table->text('deletion_reason')->nullable()->after('deleted_by');
            $table->softDeletes();

            $table->index(['created_by', 'held_at'], 'safety_talk_creator_held_idx');
        });
    }

    public function down(): void
    {
        Schema::table('safety_talk', function (Blueprint $table) {
            // MySQL memakai index gabungan ini untuk FK created_by (index otomatisnya sudah dibuang),
            // jadi siapkan index pengganti dulu supaya dropIndex tidak gagal (error 1553).
            $table->index('created_by');
            $table->dropIndex('safety_talk_creator_held_idx');
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn(['participants_count', 'verification_note', 'deletion_reason', 'deleted_at']);
        });
    }
};
