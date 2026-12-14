<?php

namespace Database\Seeders;

use App\Services\NikCodeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class DemoSeeder extends Seeder
{
    public function run(NikCodeService $nikCodes): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Demo hanya local/testing.');
        }

        DB::transaction(function () use ($nikCodes) {
            $this->call(MasterDataSeeder::class);

            $insert = function ($table, $key, $values) {
                $id = DB::table($table)->where($key)->value('id');

                return $id ?: DB::table($table)->insertGetId($key + $values + ['created_at' => now(), 'updated_at' => now()]);
            };

            $hse = $insert('departments', ['code' => 'HSE'], ['name' => 'HSE', 'is_hse' => true]);
            $ops = $insert('departments', ['code' => 'OPS'], ['name' => 'Operasional', 'is_hse' => false]);

            $statusTable = Schema::hasTable('status_karyawan') ? 'status_karyawan' : 'employment_statuses';
            $nikTable = Schema::hasTable('nik') ? 'nik' : 'employee_registry';
            $areaTable = Schema::hasTable('area_kerja') ? 'area_kerja' : 'work_areas';
            $shiftTable = Schema::hasTable('shift') ? 'shift' : 'shifts';

            $permanent = DB::table($statusTable)->where('code', 'permanent')->value('id');
            $contract = DB::table($statusTable)->where('code', 'contract')->value('id');

            foreach ([
                ['Admin Utama', 'super_admin', $hse, 'admin'],
                ['Petugas HSE', 'employee', $hse, 'hse'],
                ['Karyawan Demo', 'employee', $ops, 'karyawan'],
            ] as [$name, $role, $dept, $username]) {
                if (DB::table('users')->where('username', $username)->where('email', $username.'@safetrack.test')->exists()) {
                    continue;
                }
                $reg = DB::table($nikTable)->insertGetId([
                    'nik' => $nikCodes->next($role === 'super_admin' ? 'ADMIN' : 'EMP'),
                    'full_name' => $name,
                    'department_id' => $dept,
                    'employment_status_id' => $permanent,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('users')->insert([
                    'employee_registry_id' => $reg,
                    'department_id' => $dept,
                    'name' => $name,
                    'username' => $username,
                    'email' => $username.'@safetrack.test',
                    'password' => Hash::make('DemoOnly!2026'),
                    'role' => $role,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            foreach ([['Calon Karyawan Tetap', $permanent], ['Calon Karyawan Kontrak', $contract]] as [$name, $employmentStatus]) {
                if (! DB::table($nikTable)->where('full_name', $name)->exists()) {
                    DB::table($nikTable)->insert([
                        'nik' => $nikCodes->next('EMP'),
                        'full_name' => $name,
                        'department_id' => $ops,
                        'employment_status_id' => $employmentStatus,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $this->call(WorkAreaSeeder::class);
            $area = DB::table($areaTable)->where('name', 'PIT/Front Loading')->value('id');
            $insert($shiftTable, ['code' => 'PAGI'], ['name' => 'Pagi', 'starts_at' => '07:00', 'ends_at' => '15:00']);
            foreach (['Apakah jalur evakuasi bebas hambatan?', 'Apakah APD digunakan dengan benar?'] as $i => $q) {
                $insert('inspection_questions', ['work_area_id' => $area, 'question' => $q], ['sort_order' => $i + 1]);
            }
            $insert('sap_point_rules', ['activity' => 'hazard_verified', 'effective_from' => '2026-10-01'], ['points' => 1]);
        });
    }
}
