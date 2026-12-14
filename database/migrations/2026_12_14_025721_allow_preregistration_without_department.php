<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('nik', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable()->change();
            $table->unsignedBigInteger('employment_status_id')->nullable()->change();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('nik')->whereNull('department_id')->orWhereNull('employment_status_id')->exists()
            || DB::table('users')->whereNull('department_id')->exists()) {
            throw new RuntimeException('Lengkapi departemen dan status kepegawaian sebelum rollback.');
        }
        Schema::table('nik', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable(false)->change();
            $table->unsignedBigInteger('employment_status_id')->nullable(false)->change();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('department_id')->nullable(false)->change();
        });
    }
};
