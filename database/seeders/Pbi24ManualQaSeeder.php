<?php

namespace Database\Seeders;

use App\Models\AturanKonversiPoin;
use App\Services\SapCalculationService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class Pbi24ManualQaSeeder extends Seeder
{
    public const PASSWORD = 'DemoOnly!2026';

    private const SEEDER_TAG = '[QA-PBI24]';

    public function run(): void
    {
        if (app()->environment('testing') || in_array(DB::connection()->getDatabaseName(), ['safetrack_test', 'safetrack_dusk'], true)) {
            throw new RuntimeException('Pbi24ManualQaSeeder hanya untuk QA manual di database lokal, bukan database pengujian otomatis.');
        }

        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        DB::transaction(function () use ($now, $periodDate): void {
            $this->call(MasterDataSeeder::class);

            $hseDeptId = $this->ensureDepartment('HSE', 'HSE', true);
            $opsDeptId = $this->ensureDepartment('OPS', 'Operasional', false);

            $statusPermanentId = DB::table('status_karyawan')->where('code', 'permanent')->value('id')
                ?? DB::table('status_karyawan')->insertGetId([
                    'code' => 'permanent',
                    'name' => 'Karyawan Tetap',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            $categoryId = DB::table('kategori_temuan')->value('id')
                ?? DB::table('kategori_temuan')->insertGetId([
                    'code' => 'GEN',
                    'name' => 'Umum',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            $areaId = DB::table('area_kerja')->value('id')
                ?? DB::table('area_kerja')->insertGetId([
                    'name' => 'Area Produksi',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            $shiftId = DB::table('shift')->value('id')
                ?? DB::table('shift')->insertGetId([
                    'code' => 'PAGI',
                    'name' => 'Shift Pagi',
                    'starts_at' => '07:00',
                    'ends_at' => '15:00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

            // Pastikan akun inti tersedia
            $adminId = $this->ensureUser('DEMO001', 'Admin Utama', 'admin', 'super_admin', $hseDeptId, $statusPermanentId);
            $hseUserId = $this->ensureUser('DEMO002', 'Petugas HSE', 'hse', 'employee', $hseDeptId, $statusPermanentId);
            $karyawanId = $this->ensureUser('DEMO003', 'Karyawan Demo', 'karyawan', 'employee', $opsDeptId, $statusPermanentId);

            // Akun dummy tambahan per skenario TC PBI-24
            $qaTc02Id = $this->ensureUser('QA001', 'Budi Santoso (TC-02)', 'qa_tc02', 'employee', $opsDeptId, $statusPermanentId);
            $qaTc04Id = $this->ensureUser('QA002', 'Siti Rahma (TC-04)', 'qa_tc04', 'employee', $opsDeptId, $statusPermanentId);
            $qaTc06Id = $this->ensureUser('QA003', 'Andi Wijaya (TC-06)', 'qa_tc06', 'employee', $opsDeptId, $statusPermanentId);
            $qaTc07Id = $this->ensureUser('QA004', 'Rina Kusuma (TC-07/09)', 'qa_tc07', 'employee', $opsDeptId, $statusPermanentId);
            $qaHseBelumId = $this->ensureUser('QA005', 'Dewi Lestari (HSE Belum)', 'qa_hse_belum', 'employee', $hseDeptId, $statusPermanentId);

            $qaUserIds = [$adminId, $hseUserId, $karyawanId, $qaTc02Id, $qaTc04Id, $qaTc06Id, $qaTc07Id, $qaHseBelumId];

            // Bersihkan data QA PBI-24 sebelumnya agar seeder idempoten
            $this->cleanupPreviousQaData($qaUserIds, $periodDate);

            // Aturan konversi poin (UC-27 / PBI-24) sesuai TC-01..TC-11
            $this->seedConversionRules($now);

            // Pastikan aturan poin per aktivitas (UC-25) tersedia = 1 poin per aktivitas
            foreach (['hazard_verified', 'inspection_reviewed', 'safety_talk_published', 'resolution_accepted'] as $activity) {
                DB::table('sap_point_rules')->updateOrInsert(
                    ['activity' => $activity, 'effective_from' => '2020-01-01'],
                    ['points' => 1, 'effective_until' => null, 'created_at' => $now, 'updated_at' => $now]
                );
            }

            // 1. TC-01 / TC-05 / TC-10: Karyawan Demo (Non-HSE, tepat 10 poin -> Sepeda)
            $kHazardIds = $this->seedHazards($karyawanId, $opsDeptId, $categoryId, $areaId, 7, $now);
            $this->seedInspections($karyawanId, $opsDeptId, $areaId, $shiftId, 2, $now);
            $this->seedResolutions($karyawanId, $opsDeptId, $kHazardIds[0], 1, $now);

            // 2. TC-02: Budi Santoso (Non-HSE, 14 poin melewati ambang 10 -> Sepeda)
            $bHazardIds = $this->seedHazards($qaTc02Id, $opsDeptId, $categoryId, $areaId, 10, $now);
            $this->seedInspections($qaTc02Id, $opsDeptId, $areaId, $shiftId, 3, $now);
            $this->seedResolutions($qaTc02Id, $opsDeptId, $bHazardIds[0], 1, $now);

            // 3. TC-04: Siti Rahma (Non-HSE, 30 poin -> Sepeda + Reward Lanjutan)
            $sHazardIds = $this->seedHazards($qaTc04Id, $opsDeptId, $categoryId, $areaId, 20, $now);
            $this->seedInspections($qaTc04Id, $opsDeptId, $areaId, $shiftId, 5, $now);
            $this->seedResolutions($qaTc04Id, $opsDeptId, $sHazardIds[0], 3, $now);
            $this->seedSafetyTalks($qaTc04Id, $opsDeptId, 2, $now);

            // 4. TC-06: Andi Wijaya (Non-HSE, 12 poin -> Sepeda; void 4 entry lalu refresh untuk simulasi turun ke 8 poin)
            $this->seedHazards($qaTc06Id, $opsDeptId, $categoryId, $areaId, 12, $now);

            // 5. TC-07 & TC-09: Rina Kusuma (Non-HSE, 9 poin < ambang 10, rule nonaktif 5 poin diabaikan -> Belum Mencapai Ambang)
            $this->seedHazards($qaTc07Id, $opsDeptId, $categoryId, $areaId, 9, $now);

            // 6. TC-03 & TC-11: Petugas HSE (HSE, tepat 10 poin -> Target bulanan terpenuhi, tanpa reward Non-HSE)
            $this->seedHazards($hseUserId, $hseDeptId, $categoryId, $areaId, 6, $now);
            $this->seedInspections($hseUserId, $hseDeptId, $areaId, $shiftId, 3, $now);
            $this->seedSafetyTalks($hseUserId, $hseDeptId, 1, $now);
            $this->seedHseTargets($hseUserId, $adminId, $periodDate, $now);

            // 7. HSE Belum Terpenuhi & TC-11: Dewi Lestari (HSE, 6 poin < ambang HSE 10)
            $this->seedHazards($qaHseBelumId, $hseDeptId, $categoryId, $areaId, 4, $now);
            $this->seedInspections($qaHseBelumId, $hseDeptId, $areaId, $shiftId, 2, $now);
            $this->seedHseTargets($qaHseBelumId, $adminId, $periodDate, $now);
        });

        // Jalankan perhitungan & konversi otomatis untuk bulan berjalan
        app(SapCalculationService::class)->recalculateAll($now);
    }

    private function ensureDepartment(string $code, string $name, bool $isHse): int
    {
        $existingId = DB::table('departments')->where('code', $code)->value('id');
        if ($existingId) {
            return (int) $existingId;
        }

        return (int) DB::table('departments')->insertGetId([
            'code' => $code,
            'name' => $name,
            'is_hse' => $isHse,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function ensureUser(
        string $nik,
        string $name,
        string $username,
        string $role,
        int $departmentId,
        int $statusId
    ): int {
        $registryId = DB::table('nik')->where('nik', $nik)->value('id');
        if (! $registryId) {
            $registryId = DB::table('nik')->insertGetId([
                'nik' => $nik,
                'full_name' => $name,
                'department_id' => $departmentId,
                'employment_status_id' => $statusId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('nik')->where('id', $registryId)->update([
                'full_name' => $name,
                'department_id' => $departmentId,
                'is_active' => true,
                'updated_at' => now(),
            ]);
        }

        $userId = DB::table('users')->where('username', $username)->value('id');
        if ($userId) {
            DB::table('users')->where('id', $userId)->update([
                'name' => $name,
                'department_id' => $departmentId,
                'role' => $role,
                'is_active' => true,
                'updated_at' => now(),
            ]);

            return (int) $userId;
        }

        return (int) DB::table('users')->insertGetId([
            'employee_registry_id' => $registryId,
            'department_id' => $departmentId,
            'status_karyawan_id' => $statusId,
            'name' => $name,
            'username' => $username,
            'email' => "{$username}@safetrack.test",
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private function cleanupPreviousQaData(array $userIds, string $periodDate): void
    {
        $summaryIds = DB::table('history_sap')
            ->whereIn('user_id', $userIds)
            ->where('period', $periodDate)
            ->pluck('id');

        if ($summaryIds->isNotEmpty()) {
            DB::table('konversi_poin_sap')->whereIn('rekap_sap_id', $summaryIds)->delete();
            DB::table('history_sap')->whereIn('id', $summaryIds)->delete();
        }

        DB::table('pencapaian')
            ->whereIn('user_id', $userIds)
            ->where('period', $periodDate)
            ->delete();

        DB::table('target_safety_talks')
            ->whereIn('user_id', $userIds)
            ->where('period', $periodDate)
            ->delete();

        $qaHazardIds = DB::table('hazard_reports')
            ->where('title', 'like', self::SEEDER_TAG.'%')
            ->pluck('id');

        if ($qaHazardIds->isNotEmpty()) {
            DB::table('penyelesaian')->whereIn('hazard_report_id', $qaHazardIds)->delete();
            DB::table('hazard_reports')->whereIn('id', $qaHazardIds)->delete();
        }

        DB::table('penyelesaian')->where('description', 'like', self::SEEDER_TAG.'%')->delete();
        DB::table('daily_inspection')->where('notes', 'like', self::SEEDER_TAG.'%')->delete();
        DB::table('safety_talk')->where('topic', 'like', self::SEEDER_TAG.'%')->delete();
    }

    private function seedConversionRules(Carbon $now): void
    {
        $rules = [
            [
                'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
                'ambang_poin' => 10,
                'nama_reward' => 'Sepeda',
                'aktif' => true,
            ],
            [
                'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
                'ambang_poin' => 25,
                'nama_reward' => 'Reward Lanjutan (Voucher Belanja)',
                'aktif' => true,
            ],
            [
                'kategori' => AturanKonversiPoin::KATEGORI_NON_HSE,
                'ambang_poin' => 5,
                'nama_reward' => 'Tumbler Nonaktif (TC-09)',
                'aktif' => false,
            ],
            [
                'kategori' => AturanKonversiPoin::KATEGORI_HSE,
                'ambang_poin' => 10,
                'nama_reward' => null,
                'aktif' => true,
            ],
        ];

        foreach ($rules as $rule) {
            $exists = DB::table('aturan_konversi_poin')
                ->where('kategori', $rule['kategori'])
                ->where('ambang_poin', $rule['ambang_poin'])
                ->where('nama_reward', $rule['nama_reward'])
                ->exists();

            if ($exists) {
                DB::table('aturan_konversi_poin')
                    ->where('kategori', $rule['kategori'])
                    ->where('ambang_poin', $rule['ambang_poin'])
                    ->where('nama_reward', $rule['nama_reward'])
                    ->update(['aktif' => $rule['aktif'], 'updated_at' => $now]);
            } else {
                DB::table('aturan_konversi_poin')->insert([
                    ...$rule,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * @return array<int, int>
     */
    private function seedHazards(int $userId, int $deptId, int $categoryId, int $areaId, int $count, Carbon $now): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = (int) DB::table('hazard_reports')->insertGetId([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $userId,
                'reporter_department_id' => $deptId,
                'category_id' => $categoryId,
                'work_area_id' => $areaId,
                'title' => self::SEEDER_TAG." Temuan Bahaya #{$i}",
                'location' => "Area Kerja Blok {$i}",
                'description' => self::SEEDER_TAG." Laporan bahaya valid ke-{$i} untuk QA PBI-24.",
                'risk_level' => $i % 2 === 0 ? 'medium' : 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $ids;
    }

    private function seedInspections(int $userId, int $deptId, int $areaId, int $shiftId, int $count, Carbon $now): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::table('daily_inspection')->insert([
                'client_request_id' => (string) Str::uuid(),
                'inspector_id' => $userId,
                'department_id' => $deptId,
                'work_area_id' => $areaId,
                'shift_id' => $shiftId,
                'inspection_date' => $now->toDateString(),
                'status' => 'reviewed',
                'notes' => self::SEEDER_TAG." Inspeksi Harian #{$i}",
                'reviewed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function seedResolutions(int $userId, int $deptId, int $hazardReportId, int $count, Carbon $now): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::table('penyelesaian')->insert([
                'hazard_report_id' => $hazardReportId,
                'submitted_by' => $userId,
                'department_id' => $deptId,
                'client_request_id' => (string) Str::uuid(),
                'description' => self::SEEDER_TAG." Penyelesaian laporan bahaya #{$i}.",
                'status' => 'accepted',
                'reviewed_at' => $now,
                'submitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function seedSafetyTalks(int $userId, int $deptId, int $count, Carbon $now): void
    {
        for ($i = 1; $i <= $count; $i++) {
            DB::table('safety_talk')->insert([
                'client_request_id' => (string) Str::uuid(),
                'created_by' => $userId,
                'department_id' => $deptId,
                'topic' => self::SEEDER_TAG." Briefing Keselamatan Kerja #{$i}",
                'content' => 'Materi safety talk rutin untuk QA manual PBI-24.',
                'held_at' => $now,
                'status' => 'published',
                'published_at' => $now,
                'verified_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function seedHseTargets(int $userId, int $adminId, string $periodDate, Carbon $now): void
    {
        foreach ([
            SapCalculationService::ACTIVITY_HAZARD => 6,
            SapCalculationService::ACTIVITY_INSPECTION => 3,
            SapCalculationService::ACTIVITY_SAFETY_TALK => 1,
        ] as $activity => $targetCount) {
            DB::table('target_safety_talks')->updateOrInsert(
                ['user_id' => $userId, 'period' => $periodDate, 'activity' => $activity],
                ['target_count' => $targetCount, 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }
}
