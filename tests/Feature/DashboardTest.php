<?php

namespace Tests\Feature;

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
use App\Services\DashboardService;
use App\Services\SapCalculationService;
use Carbon\Carbon;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $employeeNonHse;
    protected User $employeeHse;
    protected Department $opsDept;
    protected Department $hseDept;
    protected HazardCategory $category;
    protected WorkArea $workArea;
    protected Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoSeeder::class);

        $this->adminUser = User::where('username', 'admin')->firstOrFail();
        $this->employeeNonHse = User::where('username', 'karyawan')->firstOrFail();
        $this->opsDept = Department::where('code', 'OPS')->firstOrFail();

        $this->hseDept = Department::where('is_hse', true)->first()
            ?? Department::create([
                'code' => 'HSE-TEST',
                'name' => 'Health Safety Environment',
                'is_hse' => true,
                'is_active' => true,
            ]);

        $this->employeeHse = User::factory()->create([
            'username' => 'karyawan_hse_test',
            'name' => 'Budi HSE Officer',
            'email' => 'budi.hse@safetrack.local',
            'role' => 'employee',
            'department_id' => $this->hseDept->id,
            'is_active' => true,
        ]);

        $this->category = HazardCategory::first() ?? HazardCategory::create([
            'code' => 'GEN',
            'name' => 'Umum',
            'is_active' => true,
        ]);
        $this->workArea = WorkArea::firstOrFail();
        $this->shift = Shift::firstOrFail();
    }

    /**
     * TC-01: Karyawan Non-HSE melihat dashboard miliknya sendiri.
     * Dashboard tampil (200 OK) hanya memuat statistik bulan berjalan, grafik 7 hari,
     * laporan terbaru, inspeksi terbaru, dan poin SAP milik karyawan tersebut.
     */
    public function test_tc_01_karyawan_non_hse_sees_own_dashboard(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        // Data milik karyawan non-HSE
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Tumpahan Oli Jalur Forklift',
            'location' => 'Gudang A',
            'description' => 'Ada genangan oli licin di jalur utama forklift.',
            'risk_level' => 'high',
            'status' => HazardReport::STATUS_OPEN,
            'reported_at' => $now,
        ]);

        // Data milik pengguna lain (tidak boleh tampil di dashboard karyawan non-HSE)
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeHse->id,
            'reporter_department_id' => $this->hseDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Laporan Rahasia Pengguna Lain',
            'location' => 'Gudang B',
            'description' => 'Milik karyawan lain.',
            'risk_level' => 'medium',
            'status' => HazardReport::STATUS_PENDING,
            'reported_at' => $now,
        ]);

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->employeeNonHse->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'submitted',
        ]);

        $talk = SafetyTalk::create([
            'client_request_id' => (string) Str::uuid(),
            'created_by' => $this->adminUser->id,
            'department_id' => $this->opsDept->id,
            'topic' => 'Briefing APD Mingguan',
            'content' => 'Wajib helm dan sepatu safety.',
            'status' => 'published',
            'held_at' => $now,
            'published_at' => $now,
            'verified_at' => $now,
        ]);

        DB::table('safety_talk_attendees')->insert([
            'safety_talk_id' => $talk->id,
            'user_id' => $this->employeeNonHse->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Reward::firstOrCreate(
            ['required_points' => 50],
            [
                'name' => 'Voucher Belanja K3',
                'description' => 'Reward untuk 50 poin SAP.',
                'is_active' => true,
            ]
        );

        SapMonthlySummary::updateOrCreate(
            ['user_id' => $this->employeeNonHse->id, 'period' => $periodDate],
            [
                'department_id' => $this->opsDept->id,
                'is_hse_snapshot' => false,
                'hazard_count' => 1,
                'inspection_count' => 1,
                'resolution_count' => 0,
                'safety_talk_count' => 1,
                'total_points' => 25,
                'target_met' => null,
                'reward_eligible' => false,
                'calculated_at' => $now,
            ]
        );

        $response = $this->actingAs($this->employeeNonHse)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            return $data['role_type'] === DashboardService::ROLE_EMPLOYEE
                && $data['is_admin'] === false
                && $data['is_hse_employee'] === false
                && $data['summary']['hazards'] === 1
                && $data['summary']['inspections'] === 1
                && $data['summary']['safety_talks'] === 1
                && $data['sap']['total_points'] === 25
                && count($data['activity_chart']['days']) === 7;
        });

        $response->assertSee('Laporan Bahaya Saya');
        $response->assertSee('Inspeksi Harian Saya');
        $response->assertSee('Safety Talk Saya');
        $response->assertSee('Grafik Aktivitas Keselamatan (7 Hari Terakhir)');
        $response->assertSee('Tumpahan Oli Jalur Forklift');
        $response->assertDontSee('Laporan Rahasia Pengguna Lain');
        $response->assertSee('Poin SAP K3');
        $response->assertSee('25');
        $response->assertDontSee('Pencapaian SAP Organisasi');
    }

    /**
     * TC-02: Karyawan Departemen HSE melihat dashboard beserta target bulanan.
     * Dashboard tampil memuat ringkasan pribadi beserta indikator pencapaian terhadap target bulanan HSE.
     */
    public function test_tc_02_karyawan_hse_sees_dashboard_with_monthly_target(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        SapTarget::create([
            'user_id' => $this->employeeHse->id,
            'period' => $periodDate,
            'activity' => SapCalculationService::ACTIVITY_HAZARD,
            'target_count' => 4,
            'created_by' => $this->adminUser->id,
        ]);

        SapTarget::create([
            'user_id' => $this->employeeHse->id,
            'period' => $periodDate,
            'activity' => SapCalculationService::ACTIVITY_INSPECTION,
            'target_count' => 2,
            'created_by' => $this->adminUser->id,
        ]);

        SapMonthlySummary::updateOrCreate(
            ['user_id' => $this->employeeHse->id, 'period' => $periodDate],
            [
                'department_id' => $this->hseDept->id,
                'is_hse_snapshot' => true,
                'hazard_count' => 2,
                'inspection_count' => 2,
                'resolution_count' => 0,
                'safety_talk_count' => 0,
                'total_points' => 14,
                'target_met' => false,
                'reward_eligible' => false,
                'calculated_at' => $now,
            ]
        );

        $response = $this->actingAs($this->employeeHse)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            if ($data['role_type'] !== DashboardService::ROLE_HSE_EMPLOYEE) {
                return false;
            }
            $targets = collect($data['sap']['targets'])->keyBy('activity');

            return $targets->has(SapCalculationService::ACTIVITY_HAZARD)
                && $targets[SapCalculationService::ACTIVITY_HAZARD]['actual'] === 2
                && $targets[SapCalculationService::ACTIVITY_HAZARD]['target'] === 4
                && $targets[SapCalculationService::ACTIVITY_HAZARD]['percent'] === 50
                && $targets[SapCalculationService::ACTIVITY_INSPECTION]['percent'] === 100
                && $targets[SapCalculationService::ACTIVITY_INSPECTION]['met'] === true;
        });

        $response->assertSee('Target Bulanan HSE');
        $response->assertSee('2 / 4 (50%)');
        $response->assertSee('2 / 2 (100%)');
        $response->assertSee('Karyawan HSE');
    }

    /**
     * TC-03: Admin melihat dashboard keseluruhan data seluruh pengguna.
     * Dashboard tampil memuat agregasi seluruh laporan bahaya, inspeksi harian,
     * safety talk, grafik 7 hari, dan SAP seluruh pengguna.
     */
    public function test_tc_03_admin_sees_overall_dashboard_across_all_users(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Panel Listrik Terbuka',
            'location' => 'Ruang Panel',
            'description' => 'Pintu panel tidak terkunci.',
            'risk_level' => 'high',
            'status' => HazardReport::STATUS_PENDING,
            'reported_at' => $now,
        ]);

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeHse->id,
            'reporter_department_id' => $this->hseDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'APAR Kadaluarsa',
            'location' => 'Koridor Utama',
            'description' => 'Tekanan APAR di zona merah.',
            'risk_level' => 'medium',
            'status' => HazardReport::STATUS_OPEN,
            'reported_at' => $now,
        ]);

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->employeeNonHse->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'submitted',
        ]);

        SapMonthlySummary::updateOrCreate(
            ['user_id' => $this->employeeNonHse->id, 'period' => $periodDate],
            [
                'department_id' => $this->opsDept->id,
                'is_hse_snapshot' => false,
                'hazard_count' => 1,
                'inspection_count' => 1,
                'resolution_count' => 0,
                'safety_talk_count' => 0,
                'total_points' => 30,
                'target_met' => null,
                'reward_eligible' => true,
                'calculated_at' => $now,
            ]
        );

        SapMonthlySummary::updateOrCreate(
            ['user_id' => $this->employeeHse->id, 'period' => $periodDate],
            [
                'department_id' => $this->hseDept->id,
                'is_hse_snapshot' => true,
                'hazard_count' => 1,
                'inspection_count' => 0,
                'resolution_count' => 0,
                'safety_talk_count' => 0,
                'total_points' => 45,
                'target_met' => true,
                'reward_eligible' => true,
                'calculated_at' => $now,
            ]
        );

        $response = $this->actingAs($this->adminUser)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            return $data['role_type'] === DashboardService::ROLE_ADMIN
                && $data['is_admin'] === true
                && $data['summary']['hazards'] >= 2
                && $data['summary']['inspections'] >= 1
                && $data['sap']['total_points'] === 75
                && count($data['activity_chart']['days']) === 7
                && $data['admin_overview'] !== null;
        });

        $response->assertSee('Total Laporan Bahaya');
        $response->assertSee('Panel Listrik Terbuka');
        $response->assertSee('APAR Kadaluarsa');
        $response->assertSee('Pencapaian SAP Organisasi');
        $response->assertSee('Peringkat Poin Tertinggi Bulan Ini');
        $response->assertSee('Budi HSE Officer');
    }

    /**
     * TC-04: Guest dialihkan ke halaman login.
     * Akses URL /dashboard tanpa login dialihkan ke halaman /login.
     */
    public function test_tc_04_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertStatus(302);
        $response->assertRedirect(route('login'));
    }
}
