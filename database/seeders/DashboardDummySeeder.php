<?php

namespace Database\Seeders;

use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\Reward;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\NikCodeService;
use App\Services\SapCalculationService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class DashboardDummySeeder extends Seeder
{
    private const DUMMY_PREFIX = 'dash-dummy-';

    public function run(NikCodeService $nikCodes): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('DashboardDummySeeder hanya boleh dijalankan di environment local/testing.');
        }

        // Pastikan data dasar DemoSeeder tersedia
        if (! User::where('username', 'admin')->exists()) {
            $this->call(DemoSeeder::class);
        }

        DB::transaction(function () use ($nikCodes) {
            $now = Carbon::now();
            $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

            $admin = User::where('username', 'admin')->firstOrFail();
            $hseUser = User::where('username', 'hse')->firstOrFail();
            $karyawanUser = User::where('username', 'karyawan')->firstOrFail();

            $hseDept = Department::where('code', 'HSE')->firstOrFail();
            $opsDept = Department::where('code', 'OPS')->firstOrFail();

            // Pastikan kategori, area kerja, dan shift tersedia
            $category = HazardCategory::first() ?? HazardCategory::create([
                'code' => 'K3-UMUM',
                'name' => 'Bahaya Umum K3',
                'is_active' => true,
            ]);

            $workAreas = WorkArea::where('is_active', true)->get();
            if ($workAreas->isEmpty()) {
                $this->call(WorkAreaSeeder::class);
                $workAreas = WorkArea::where('is_active', true)->get();
            }

            $shift = Shift::first() ?? Shift::create([
                'code' => 'PAGI',
                'name' => 'Pagi',
                'starts_at' => '07:00',
                'ends_at' => '15:00',
                'is_active' => true,
            ]);

            // Tambah 2 karyawan tambahan agar leaderboard Admin lebih lengkap
            $extraUsers = $this->ensureExtraDemoEmployees($hseDept->id, $opsDept->id, $nikCodes);
            $allEmployees = collect([$hseUser, $karyawanUser])->merge($extraUsers)->values();

            // Bersihkan data dummy sebelumnya secara permanen (termasuk soft-deleted) agar idempotent
            $oldTalkIds = SafetyTalk::withTrashed()
                ->where('client_request_id', 'like', self::DUMMY_PREFIX.'%')
                ->pluck('id');
            if ($oldTalkIds->isNotEmpty()) {
                DB::table('safety_talk_attendees')->whereIn('safety_talk_id', $oldTalkIds)->delete();
                DB::table('safety_talk_reads')->whereIn('safety_talk_id', $oldTalkIds)->delete();
                SafetyTalk::withTrashed()->whereIn('id', $oldTalkIds)->forceDelete();
            }
            HazardReport::withTrashed()->where('client_request_id', 'like', self::DUMMY_PREFIX.'%')->forceDelete();
            DailyInspection::where('client_request_id', 'like', self::DUMMY_PREFIX.'%')->delete();

            // 1. Seed Laporan Bahaya tersebar di 7 hari terakhir (variasi status & risiko)
            $hazardTemplates = [
                ['Kabel Power Terkelupas di Workshop', 'Workshop Mekanik', 'high', HazardReport::STATUS_PENDING],
                ['Genangan Oli Licin di Jalur Forklift', 'Gudang Logistik A', 'high', HazardReport::STATUS_OPEN],
                ['Rambu Jalur Evakuasi Tertutup Palet', 'Area Loading Dock', 'medium', HazardReport::STATUS_IN_PROGRESS],
                ['Lampu Penerangan Koridor Redup', 'Koridor Produksi B', 'low', HazardReport::STATUS_CLOSED],
                ['APAR Blok C Mendekati Masa Kadaluarsa', 'Gedung Operasional', 'medium', HazardReport::STATUS_OPEN],
                ['Pagar Pengaman Tangga Longgar', 'Pit / Front Loading', 'high', HazardReport::STATUS_IN_PROGRESS],
                ['Tumpukan Kardus Dekat Panel Listrik', 'Ruang Panel Utama', 'high', HazardReport::STATUS_PENDING],
                ['Selang Kompresor Bocor Halus', 'Area Maintenance', 'low', HazardReport::STATUS_CLOSED],
                ['Helm Pengunjung Tidak Tersedia di Pos', 'Pos Keamanan Utara', 'low', HazardReport::STATUS_CLOSED],
                ['Ventilasi Ruang Kimia Kurang Optimal', 'Gudang Bahan Kimia', 'medium', HazardReport::STATUS_OPEN],
                ['Permukaan Jalan Tambang Berlubang', 'Hauling Road KM 4', 'high', HazardReport::STATUS_IN_PROGRESS],
                ['Kunci LOTO Belum Terpasang di Mesin 2', 'Line Produksi 2', 'high', HazardReport::STATUS_PENDING],
            ];

            // Pola harian 7 hari terakhir (H-6 s.d. H-0): [jumlah_hazard, jumlah_inspeksi, jumlah_safety_talk]
            $dailyPattern = [
                6 => ['hazards' => 2, 'inspections' => 1, 'talks' => 1],
                5 => ['hazards' => 1, 'inspections' => 2, 'talks' => 1],
                4 => ['hazards' => 3, 'inspections' => 2, 'talks' => 1],
                3 => ['hazards' => 2, 'inspections' => 1, 'talks' => 2],
                2 => ['hazards' => 4, 'inspections' => 3, 'talks' => 1],
                1 => ['hazards' => 2, 'inspections' => 2, 'talks' => 2],
                0 => ['hazards' => 3, 'inspections' => 2, 'talks' => 1],
            ];

            $hazardIndex = 0;
            $talkTopics = [
                'Briefing Penggunaan APD Wajib di Area Kerja',
                'Pencegahan Bahaya Listrik & Prosedur LOTO',
                'Keselamatan Berkendara & Jalur Hauling',
                'Penanganan Tumpahan Bahan Kimia (B3)',
                'Ergonomi Kerja & Pencegahan Kelelahan',
                'Tanggap Darurat Kebakaran & Penggunaan APAR',
                'Housekeeping 5R di Area Workshop',
                'Identifikasi Bahaya Sebelum Memulai Pekerjaan (JSA)',
                'Keselamatan Bekerja di Ketinggian',
            ];
            $talkIndex = 0;

            foreach ($dailyPattern as $daysAgo => $counts) {
                $targetDate = $now->copy()->subDays($daysAgo)->setTime(9, 30);

                // Hazard Reports hari ini
                for ($h = 0; $h < $counts['hazards']; $h++) {
                    $tpl = $hazardTemplates[$hazardIndex % count($hazardTemplates)];
                    // Rotasi pelapor agar karyawan, hse, dan karyawan lain semua punya data di 7 hari terakhir
                    $reporter = $allEmployees[($hazardIndex) % $allEmployees->count()];
                    $area = $workAreas[$hazardIndex % $workAreas->count()];

                    HazardReport::create([
                        'client_request_id' => self::DUMMY_PREFIX."hz-{$daysAgo}-{$h}",
                        'reporter_id' => $reporter->id,
                        'reporter_department_id' => $reporter->department_id,
                        'repair_department_id' => $opsDept->id,
                        'category_id' => $category->id,
                        'work_area_id' => $area->id,
                        'title' => $tpl[0],
                        'location' => $tpl[1],
                        'description' => "Temuan K3 dummy untuk visualisasi grafik dashboard ({$tpl[0]}).",
                        'risk_level' => $tpl[2],
                        'status' => $tpl[3],
                        'reported_at' => $targetDate->copy()->addMinutes($h * 35),
                        'verified_at' => $tpl[3] !== HazardReport::STATUS_PENDING ? $targetDate->copy()->addHours(1) : null,
                    ]);
                    $hazardIndex++;
                }

                // Daily Inspections hari ini
                for ($ins = 0; $ins < $counts['inspections']; $ins++) {
                    $inspector = $allEmployees[($daysAgo + $ins) % $allEmployees->count()];
                    $area = $workAreas[($daysAgo + $ins) % $workAreas->count()];
                    $status = ($daysAgo > 1) ? 'reviewed' : 'submitted';

                    DailyInspection::create([
                        'client_request_id' => self::DUMMY_PREFIX."ins-{$daysAgo}-{$ins}",
                        'inspector_id' => $inspector->id,
                        'department_id' => $inspector->department_id,
                        'work_area_id' => $area->id,
                        'shift_id' => $shift->id,
                        'inspection_date' => $targetDate->toDateString(),
                        'status' => $status,
                        'reviewed_at' => $status === 'reviewed' ? $targetDate->copy()->addHours(2) : null,
                        'notes' => 'Inspeksi rutin kondisi area kerja & kepatuhan APD.',
                    ]);
                }

                // Safety Talks hari ini
                for ($t = 0; $t < $counts['talks']; $t++) {
                    $topic = $talkTopics[$talkIndex % count($talkTopics)];
                    $creator = ($talkIndex % 2 === 0) ? $hseUser : $admin;

                    $talk = SafetyTalk::create([
                        'client_request_id' => self::DUMMY_PREFIX."st-{$daysAgo}-{$t}",
                        'created_by' => $creator->id,
                        'department_id' => $hseDept->id,
                        'topic' => $topic,
                        'content' => "Materi safety talk harian mengenai {$topic}.",
                        'status' => 'published',
                        'held_at' => $targetDate->copy()->addHours(1 + $t),
                        'published_at' => $targetDate->copy()->addHours(1 + $t),
                        'verified_by' => $admin->id,
                        'verified_at' => $targetDate->copy()->addHours(2 + $t),
                    ]);

                    // Daftarkan karyawan & hse sebagai peserta agar grafik masing-masing role terisi
                    foreach ([$karyawanUser, $hseUser] as $attendee) {
                        DB::table('safety_talk_attendees')->updateOrInsert(
                            ['safety_talk_id' => $talk->id, 'user_id' => $attendee->id],
                            ['created_at' => $targetDate, 'updated_at' => $targetDate]
                        );
                    }

                    $talkIndex++;
                }
            }

            // 2. Seed Rewards agar progres reward Karyawan Non-HSE tampil
            $rewardBronze = Reward::firstOrCreate(
                ['required_points' => 20],
                ['name' => 'Tumbler Safety SafeTrack', 'description' => 'Reward untuk 20 poin SAP.', 'is_active' => true]
            );
            Reward::firstOrCreate(
                ['required_points' => 50],
                ['name' => 'Voucher Belanja K3 Rp 250.000', 'description' => 'Reward untuk 50 poin SAP.', 'is_active' => true]
            );
            Reward::firstOrCreate(
                ['required_points' => 100],
                ['name' => 'Jaket Eksklusif Zero Accident', 'description' => 'Reward untuk 100 poin SAP.', 'is_active' => true]
            );

            // 3. Seed Target Bulanan HSE untuk akun `hse`
            $hseTargets = [
                SapCalculationService::ACTIVITY_HAZARD => 6,
                SapCalculationService::ACTIVITY_INSPECTION => 5,
                SapCalculationService::ACTIVITY_SAFETY_TALK => 6,
                SapCalculationService::ACTIVITY_RESOLUTION => 3,
            ];

            foreach ($hseTargets as $activity => $targetCount) {
                SapTarget::updateOrCreate(
                    [
                        'user_id' => $hseUser->id,
                        'period' => $periodDate,
                        'activity' => $activity,
                    ],
                    [
                        'target_count' => $targetCount,
                        'created_by' => $admin->id,
                    ]
                );
            }

            // 4. Seed Rekap SAP Bulanan (history_sap) agar kartu SAP & Leaderboard Admin terisi
            $sapSeeds = [
                [
                    'user' => $hseUser,
                    'is_hse' => true,
                    'hazard' => 5,
                    'inspection' => 5,
                    'safety_talk' => 6,
                    'resolution' => 2,
                    'points' => 64,
                    'target_met' => false,
                    'reward_eligible' => true,
                    'reward_id' => $rewardBronze->id,
                ],
                [
                    'user' => $karyawanUser,
                    'is_hse' => false,
                    'hazard' => 4,
                    'inspection' => 3,
                    'safety_talk' => 5,
                    'resolution' => 1,
                    'points' => 35,
                    'target_met' => null,
                    'reward_eligible' => true,
                    'reward_id' => $rewardBronze->id,
                ],
                [
                    'user' => $extraUsers[0],
                    'is_hse' => true,
                    'hazard' => 6,
                    'inspection' => 6,
                    'safety_talk' => 5,
                    'resolution' => 3,
                    'points' => 78,
                    'target_met' => true,
                    'reward_eligible' => true,
                    'reward_id' => $rewardBronze->id,
                ],
                [
                    'user' => $extraUsers[1],
                    'is_hse' => false,
                    'hazard' => 3,
                    'inspection' => 2,
                    'safety_talk' => 3,
                    'resolution' => 1,
                    'points' => 28,
                    'target_met' => null,
                    'reward_eligible' => true,
                    'reward_id' => $rewardBronze->id,
                ],
            ];

            foreach ($sapSeeds as $seed) {
                SapMonthlySummary::updateOrCreate(
                    [
                        'user_id' => $seed['user']->id,
                        'period' => $periodDate,
                    ],
                    [
                        'department_id' => $seed['user']->department_id,
                        'is_hse_snapshot' => $seed['is_hse'],
                        'hazard_count' => $seed['hazard'],
                        'inspection_count' => $seed['inspection'],
                        'safety_talk_count' => $seed['safety_talk'],
                        'resolution_count' => $seed['resolution'],
                        'total_points' => $seed['points'],
                        'target_met' => $seed['target_met'],
                        'reward_eligible' => $seed['reward_eligible'],
                        'eligible_reward_id' => $seed['reward_id'],
                        'calculated_at' => $now,
                    ]
                );
            }
        });
    }

    /**
     * Membuat 2 akun karyawan dummy tambahan untuk memperkaya grafik & leaderboard Admin.
     *
     * @return array<int, User>
     */
    private function ensureExtraDemoEmployees(int $hseDeptId, int $opsDeptId, NikCodeService $nikCodes): array
    {
        $statusTable = Schema::hasTable('status_karyawan') ? 'status_karyawan' : 'employment_statuses';
        $nikTable = Schema::hasTable('nik') ? 'nik' : 'employee_registry';
        $permanentId = DB::table($statusTable)->where('code', 'permanent')->value('id')
            ?? DB::table($statusTable)->value('id');

        $specs = [
            ['Rina Safitri (HSE)', 'rina_hse', $hseDeptId],
            ['Andi Pratama (OPS)', 'andi_ops', $opsDeptId],
        ];

        $users = [];
        foreach ($specs as [$name, $username, $deptId]) {
            $existingUser = User::where('username', $username)->first();
            if ($existingUser) {
                $users[] = $existingUser;

                continue;
            }
            $regId = DB::table($nikTable)->where('full_name', $name)->value('id');
            if (! $regId) {
                $regId = DB::table($nikTable)->insertGetId([
                    'nik' => $nikCodes->next('EMP'),
                    'full_name' => $name,
                    'department_id' => $deptId,
                    'employment_status_id' => $permanentId,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $user = User::where('username', $username)->first();
            if (! $user) {
                $user = User::create([
                    'employee_registry_id' => $regId,
                    'department_id' => $deptId,
                    'name' => $name,
                    'username' => $username,
                    'email' => $username.'@safetrack.test',
                    'password' => Hash::make('DemoOnly!2026'),
                    'role' => 'employee',
                    'is_active' => true,
                ]);
            }

            $users[] = $user;
        }

        return $users;
    }
}
