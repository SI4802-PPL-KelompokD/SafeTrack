<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\User;
use App\Services\NikCodeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Pbi23SapSeeder extends Seeder
{
    public const MONTH = '2026-12-01';

    public const DUSK_TIME_UTC = '2026-12-20 03:00:00';

    public function run(): void
    {
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'safetrack_dusk'
            || DB::scalar('SELECT DATABASE()') !== 'safetrack_dusk') {
            throw new RuntimeException('Data contoh ST-27 hanya untuk safetrack_dusk.');
        }

        DB::transaction(function (): void {
            if (User::withTrashed()->doesntExist()) {
                $this->call(DemoSeeder::class);
            }
            foreach (['budi' => 'Budi Santoso', 'sari' => 'Sari Utami', 'andi' => 'Andi Pratama'] as $key => $name) {
                $this->employee($key, $name);
            }
        });
    }

    public function employee(string $key, string $name): User
    {
        $username = match ($key) {
            'andi' => 'andi_ops',
            'budi', 'sari' => 'st27_'.$key,
            default => $key,
        };
        $aliases = $key === 'andi' ? ['andi_ops', 'st27_andi'] : [$username];
        $existing = User::withTrashed()->whereIn('username', $aliases)->first();
        if ($existing) {
            if ($existing->trashed() || ! $existing->is_active || $existing->role !== 'employee') {
                throw new RuntimeException("Akun {$username} tidak tersedia sebagai karyawan aktif.");
            }

            return $existing;
        }

        $employee = User::factory()->create([
            'username' => $username,
            'name' => $name,
            'email' => $username.'@safetrack.test',
            'department_id' => Department::where('code', 'OPS')->firstOrFail()->id,
            'password' => 'DemoOnly!2026',
        ]);
        DB::table('nik')->where('id', $employee->employee_registry_id)->update([
            'nik' => app(NikCodeService::class)->next('EMP'),
            'full_name' => $name,
        ]);

        return $employee;
    }
}
