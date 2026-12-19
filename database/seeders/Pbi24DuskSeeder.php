<?php

namespace Database\Seeders;

use App\Models\AturanKonversiPoin;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\SafetyTalk;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class Pbi24DuskSeeder extends Seeder
{
    public const VOUCHER = 'Reward Lanjutan (Voucher Belanja)';

    /** Contoh manual untuk tiga akun demo yang belum punya rekap Desember. */
    public function run(SapCalculationService $calculator): void
    {
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || DB::scalar('SELECT DATABASE()') !== 'safetrack_dusk'
            || DB::scalar('SELECT @@datadir') !== '/Applications/XAMPP/xamppfiles/var/mysql/') {
            throw new RuntimeException('Data contoh ST-28 hanya untuk safetrack_dusk pada XAMPP.');
        }

        DB::transaction(function () use ($calculator): void {
            $admin = User::where('username', 'admin')->sole();
            $this->prepareRules();
            foreach (['dusk_karyawan_b' => 30, 'hse' => 10, 'rina_hse' => 12] as $username => $points) {
                $user = User::where('username', $username)->where('role', 'employee')->lockForUpdate()->sole();
                if ($user->sapMonthlySummaries()->where('period', Pbi23SapSeeder::MONTH)->exists()) {
                    continue;
                }

                $isHse = (bool) $user->department->is_hse;
                $this->activities($user, $admin, Pbi23SapSeeder::MONTH, $points, $isHse);
                if ($isHse) {
                    SapTarget::firstOrCreate([
                        'user_id' => $user->id, 'period' => Pbi23SapSeeder::MONTH,
                        'activity' => SapCalculationService::ACTIVITY_HAZARD,
                    ], ['target_count' => $points === 12 ? 15 : 6, 'created_by' => $admin->id]);
                }
                $summary = $calculator->calculateForUser($user, Pbi23SapSeeder::MONTH);
                $expected = $isHse ? ['Target bulanan terpenuhi'] : ['Sepeda', self::VOUCHER];
                if ($summary->total_points !== $points || $summary->conversions->pluck('keterangan')->all() !== $expected) {
                    throw new RuntimeException("Rekap contoh {$username} tidak sesuai. Perubahan dibatalkan.");
                }
            }
        });
    }

    private function prepareRules(): void
    {
        foreach (['NON_HSE' => 'Sepeda Pribadi', 'HSE' => null] as $category => $name) {
            AturanKonversiPoin::where('kategori', $category)->where('ambang_poin', 1)
                ->whereNull('reward_id')->where('nama_reward', $name)->where('aktif', true)
                ->update(['aktif' => false]);
        }

        foreach ([10 => 'Sepeda', 25 => self::VOUCHER, 50 => 'Jaket K3'] as $points => $reward) {
            AturanKonversiPoin::firstOrCreate([
                'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
                'ambang_poin' => $points, 'nama_reward' => $reward, 'aktif' => true,
            ]);
        }
        AturanKonversiPoin::firstOrCreate([
            'kategori' => AturanKonversiPoin::KATEGORI_HSE, 'ambang_poin' => 10, 'aktif' => true,
        ]);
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

    public function activities(User $user, User $admin, string $period, int $points, bool $isHse): void
    {
        $counts = self::activityCounts($points, $isHse);
        $date = Carbon::parse($period, IdFormat::TZ)->startOfMonth()->addHours(10)->utc();
        $fixtures = new Pbi23SapSeeder;
        Model::withoutEvents(function () use ($user, $admin, $date, $fixtures, $counts): void {
            $hazards = HazardReport::factory()->open()->count($counts['hazard_count'])
                ->sequence(fn (Sequence $sequence): array => [
                    'title' => 'Pemeriksaan jalur evakuasi blok '.($sequence->index + 1),
                    'location' => 'Area produksi blok '.($sequence->index + 1),
                ])->create([
                    'reporter_id' => $user->id, 'reported_at' => $date, 'verified_at' => $date,
                    'description' => 'Material menutup akses ke jalur evakuasi.',
                    'immediate_action' => 'Pasang rambu dan pindahkan material.',
                ]);

            for ($i = 0; $i < $counts['inspection_count']; $i++) {
                $fixtures->inspection($user, $date->copy()->addDays($i)->toDateString());
            }
            for ($i = 0; $i < $counts['safety_talk_count']; $i++) {
                $held = $date->copy()->addDays($i);
                SafetyTalk::factory()->byUser($user)->verified($admin)->create([
                    'topic' => 'Keselamatan di area produksi '.($i + 1), 'held_at' => $held,
                    'verified_at' => $held, 'published_at' => $held,
                ]);
            }
            foreach ($hazards->take($counts['resolution_count']) as $report) {
                $fixtures->submission($report, $user, $date->toDateTimeString())->update([
                    'status' => HazardResolution::STATUS_ACCEPTED, 'reviewed_by' => $admin->id, 'reviewed_at' => $date,
                ]);
                $report->update(['status' => HazardReport::STATUS_CLOSED, 'closed_at' => $date]);
            }
        });
    }
}
