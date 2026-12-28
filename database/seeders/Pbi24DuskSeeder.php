<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\SapActivityCollector;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Pbi24DuskSeeder extends Seeder
{
    public const VOUCHER = 'Reward Lanjutan (Voucher Belanja)';

    /** Hanya hitung dari aktivitas pengguna yang sudah ada. Aturan dikelola melalui ST-26. */
    public function run(SapCalculationService $calculator): void
    {
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || DB::scalar('SELECT DATABASE()') !== 'safetrack_dusk'
            || DB::scalar('SELECT @@datadir') !== '/Applications/XAMPP/xamppfiles/var/mysql/') {
            throw new RuntimeException('Data contoh ST-28 hanya untuk safetrack_dusk pada XAMPP.');
        }

        $employees = User::whereIn('username', ['dusk_karyawan_b', 'hse', 'rina_hse'])
            ->where('role', 'employee')->where('is_active', true)->whereNotNull('department_id')->get();
        $collector = app(SapActivityCollector::class);
        $period = Carbon::parse(Pbi23SapSeeder::MONTH, IdFormat::TZ);
        foreach ($employees as $employee) {
            if (array_sum($collector->collectForUser($employee->id, $period)['counts']) > 0) {
                $calculator->calculateForUser($employee, $period);
            }
        }
    }

    /** @return array{hazard_count:int,inspection_count:int,safety_talk_count:int,resolution_count:int} */
    public static function activityCounts(int $points, bool $isHse): array
    {
        [$reports, $inspections, $talks, $resolutions] = match (true) {
            $points === 10 && $isHse => [6, 3, 1, 0],
            $points === 10 => [7, 2, 0, 1],
            $points === 14 => [10, 3, 0, 1],
            $points === 30 => [20, 5, 2, 3],
            default => [$points, 0, 0, 0],
        };

        return [
            'hazard_count' => $reports,
            'inspection_count' => $inspections,
            'safety_talk_count' => $talks,
            'resolution_count' => $resolutions,
        ];
    }
}
