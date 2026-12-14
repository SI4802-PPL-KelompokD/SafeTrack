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
        if (! Schema::hasTable('nik_sequences')) {
            Schema::create('nik_sequences', function (Blueprint $table): void {
                $table->string('prefix', 10)->primary();
                $table->unsignedBigInteger('last_number')->default(0);
            });
        }
        if (! Schema::hasColumn('nik', 'legacy_nik')) {
            Schema::table('nik', function (Blueprint $table): void {
                $table->string('legacy_nik', 40)->nullable()->index();
            });
        }

        DB::transaction(function (): void {
            $employees = DB::table('nik')->orderBy('id')->lockForUpdate()->get();
            $roles = DB::table('users')->pluck('role', 'employee_registry_id');
            $counts = ['EMP' => 0, 'ADMIN' => 0];
            $positions = ['EMP' => 0, 'ADMIN' => 0];
            $pattern = '/\A(EMP|ADMIN)-(00[1-9]|0[1-9][0-9]|[1-9][0-9]{2,})\z/';
            $reserved = [];
            foreach ($employees as $employee) {
                foreach ([$employee->nik, $employee->legacy_nik] as $code) {
                    if ($code !== null && preg_match($pattern, $code, $parts) === 1) {
                        if (strlen($parts[2]) > 18) {
                            throw new RuntimeException('Nomor NIK lama melampaui kapasitas penomoran.');
                        }
                        $reserved[$code] = true;
                        $counts[$parts[1]] = max($counts[$parts[1]], (int) $parts[2]);
                    }
                }
            }
            $mapping = [];
            foreach ($employees as $employee) {
                $prefix = in_array($roles->get($employee->id), ['admin', 'super_admin'], true) ? 'ADMIN' : 'EMP';
                if (preg_match($pattern, $employee->nik, $parts) === 1 && $parts[1] === $prefix) {
                    $code = $employee->nik;
                } else {
                    do {
                        $positions[$prefix]++;
                        $code = $prefix.'-'.str_pad((string) $positions[$prefix], 3, '0', STR_PAD_LEFT);
                    } while (isset($reserved[$code]));
                    $reserved[$code] = true;
                    $counts[$prefix] = max($counts[$prefix], $positions[$prefix]);
                }
                $mapping[$employee->id] = $code;
                DB::table('nik')->where('id', $employee->id)->update([
                    'legacy_nik' => $employee->legacy_nik ?? $employee->nik,
                    'nik' => 'TMP'.bin2hex(random_bytes(4)).'-'.$employee->id,
                ]);
            }
            foreach ($mapping as $id => $code) {
                DB::table('nik')->where('id', $id)->update(['nik' => $code]);
            }
            foreach ($counts as $prefix => $number) {
                DB::table('nik_sequences')->updateOrInsert(['prefix' => $prefix], ['last_number' => $number]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Kembalikan kode NIK lama dari legacy_nik (dua tahap agar unique index nik tidak bentrok).
        // Penomoran ulang tetap aman: up() menghitung ulang nik_sequences dari data yang ada.
        if (Schema::hasColumn('nik', 'legacy_nik')) {
            DB::transaction(function (): void {
                $rows = DB::table('nik')->whereNotNull('legacy_nik')->orderBy('id')->lockForUpdate()->get(['id', 'legacy_nik']);
                foreach ($rows as $row) {
                    DB::table('nik')->where('id', $row->id)->update(['nik' => 'TMP'.bin2hex(random_bytes(4)).'-'.$row->id]);
                }
                foreach ($rows as $row) {
                    DB::table('nik')->where('id', $row->id)->update(['nik' => $row->legacy_nik]);
                }
            });

            Schema::table('nik', function (Blueprint $table): void {
                $table->dropIndex(['legacy_nik']);
                $table->dropColumn('legacy_nik');
            });
        }

        Schema::dropIfExists('nik_sequences');
    }
};
