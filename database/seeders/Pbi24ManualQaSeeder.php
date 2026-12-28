<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\SapActivityCollector;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Pbi24ManualQaSeeder extends Seeder
{
    /** Gunakan sumber yang sudah ada tanpa mengatur ulang akun, riwayat, target, atau aturan. */
    public function run(SapActivityCollector $collector, SapCalculationService $calculator): void
    {
        if (! app()->environment('local') || DB::getDefaultConnection() !== 'mysql'
            || DB::scalar('SELECT DATABASE()') !== 'safetrack'
            || DB::scalar('SELECT @@datadir') !== '/Applications/XAMPP/xamppfiles/var/mysql/') {
            throw new RuntimeException('Pengecekan manual ST-28 hanya untuk safetrack lokal di XAMPP.');
        }
        $period = now(IdFormat::TZ)->startOfMonth();
        $employees = User::whereIn('username', ['karyawan', 'qa_tc02', 'qa_tc04', 'qa_tc06', 'qa_tc07', 'hse', 'qa_hse_belum'])
            ->where('role', 'employee')->where('is_active', true)->whereNotNull('department_id')->get();

        foreach ($employees as $employee) {
            $activities = $collector->collectForUser($employee->id, $period);
            if (array_sum($activities['counts']) === 0) {
                $this->command?->line("{$employee->username} belum memiliki aktivitas SAP pada periode ini.");

                continue;
            }

            $summary = $calculator->calculateForUser($employee, $period);
            $this->command?->line("{$employee->username} memperoleh {$summary->total_points} poin SAP.");
        }
    }
}
