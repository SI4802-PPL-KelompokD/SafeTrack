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
     * TC-01: Akses GET /dashboard oleh akun Karyawan (Operasional / Non-HSE).
     * Kartu ringkasan, grafik 7 hari, laporan terbaru, inspeksi terbaru, dan poin SAP pribadi tampil.
     */
    public function test_tc_01_employee_operational_sees_personal_dashboard(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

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
        $response->assertSee('Poin SAP K3');
        $response->assertSee('25');
        $response->assertDontSee('Pencapaian SAP Organisasi');
        $response->assertDontSee('Akses Cepat Admin/HSE');
    }

    /**
     * TC-02: Akses GET /dashboard oleh akun Karyawan Departemen HSE.
     * Ringkasan pribadi beserta progres dan status pencapaian target bulanan tampil.
     */
    public function test_tc_02_hse_employee_sees_personal_summary_with_monthly_target_progress(): void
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
     * TC-03: Akses GET /dashboard oleh akun Admin / Super Admin.
     * Ringkasan total seluruh pengguna, grafik 7 hari organisasi, laporan & inspeksi terbaru seluruh pengguna tampil.
     */
    public function test_tc_03_admin_sees_overall_organization_dashboard_across_all_users(): void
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
                && $data['admin_overview'] !== null
                && $data['admin_overview']['pending_verifications'] >= 1;
        });

        $response->assertSee('Total Laporan Bahaya');
        $response->assertSee('Panel Listrik Terbuka');
        $response->assertSee('APAR Kadaluarsa');
        $response->assertSee('Pencapaian SAP Organisasi');
        $response->assertSee('Peringkat Poin Tertinggi Bulan Ini');
        $response->assertSee('Budi HSE Officer');
    }

    /**
     * TC-04: Data aktivitas selama 7 hari terakhir di database.
     * Grafik 7 hari terakhir merender jumlah aktivitas harian secara tepat untuk 7 tanggal terakhir.
     */
    public function test_tc_04_last_7_days_activity_chart_renders_exact_daily_counts(): void
    {
        $now = Carbon::now();
        $twoDaysAgo = $now->copy()->subDays(2);
        $tenDaysAgo = $now->copy()->subDays(10);

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Hazard 2 Hari Lalu',
            'location' => 'Area 1',
            'description' => 'Deskripsi hazard.',
            'risk_level' => 'low',
            'status' => HazardReport::STATUS_OPEN,
            'reported_at' => $twoDaysAgo,
        ]);

        // Aktivitas di luar 7 hari terakhir (tidak boleh masuk bucket grafik 7 hari)
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Hazard 10 Hari Lalu',
            'location' => 'Area Lama',
            'description' => 'Di luar rentang 7 hari.',
            'risk_level' => 'low',
            'status' => HazardReport::STATUS_CLOSED,
            'reported_at' => $tenDaysAgo,
        ]);

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->employeeNonHse->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $twoDaysAgo->toDateString(),
            'status' => 'submitted',
        ]);

        $response = $this->actingAs($this->employeeNonHse)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) use ($twoDaysAgo) {
            $chart = $data['activity_chart'];
            $targetBucket = collect($chart['days'])->firstWhere('date', $twoDaysAgo->toDateString());

            return count($chart['days']) === 7
                && $targetBucket !== null
                && $targetBucket['hazards'] === 1
                && $targetBucket['inspections'] === 1
                && $targetBucket['safety_talks'] === 0
                && $targetBucket['total'] === 2
                && $chart['total_7_days'] === 2;
        });
    }

    /**
     * TC-05: Data laporan bahaya, inspeksi, dan SAP bulan berjalan.
     * Bagian Laporan Terbaru, Inspeksi Terbaru, dan Pencapaian SAP menampilkan data mutakhir,
     * serta kartu ringkasan hanya menghitung bulan berjalan (tidak termasuk bulan sebelumnya).
     */
    public function test_tc_05_latest_sections_and_current_month_summary_show_up_to_date_data(): void
    {
        $now = Carbon::now();
        $lastMonth = $now->copy()->subMonthNoOverflow();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        // Data bulan lalu (TIDAK masuk hitungan kartu ringkasan bulan berjalan)
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Laporan Bulan Lalu',
            'location' => 'Gudang Lama',
            'description' => 'Data bulan sebelumnya.',
            'risk_level' => 'low',
            'status' => HazardReport::STATUS_CLOSED,
            'reported_at' => $lastMonth,
        ]);

        // Data bulan berjalan (mutakhir)
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeNonHse->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Laporan Mutakhir Bulan Ini',
            'location' => 'Area Produksi',
            'description' => 'Data terbaru bulan berjalan.',
            'risk_level' => 'high',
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
            'status' => 'reviewed',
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
                'total_points' => 42,
                'target_met' => null,
                'reward_eligible' => false,
                'calculated_at' => $now,
            ]
        );

        $response = $this->actingAs($this->employeeNonHse)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            return $data['summary']['hazards'] === 1
                && $data['summary']['inspections'] === 1
                && $data['sap']['total_points'] === 42
                && $data['latest_hazards']->first()->title === 'Laporan Mutakhir Bulan Ini';
        });

        $response->assertSee('Laporan Bahaya Terbaru');
        $response->assertSee('Laporan Mutakhir Bulan Ini');
        $response->assertSee('Inspeksi Harian Terbaru');
        $response->assertSee($this->workArea->name);
        $response->assertSee('Pencapaian SAP Pribadi');
        $response->assertSee('42');
    }

    /**
     * TC-06: Akses GET /dashboard oleh Karyawan A ketika Karyawan B punya data.
     * Hanya data Karyawan A yang tampil di kartu dan daftar (tidak ada kebocoran data).
     */
    public function test_tc_06_employee_a_does_not_see_employee_b_data(): void
    {
        $now = Carbon::now();

        $employeeA = $this->employeeNonHse;
        $employeeB = User::factory()->create([
            'username' => 'karyawan_b_isolasi',
            'name' => 'Karyawan B Rahasia',
            'email' => 'karyawan.b@safetrack.local',
            'role' => 'employee',
            'department_id' => $this->opsDept->id,
            'is_active' => true,
        ]);

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $employeeA->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Laporan Khusus Karyawan A',
            'location' => 'Gudang A',
            'description' => 'Hanya milik Karyawan A.',
            'risk_level' => 'medium',
            'status' => HazardReport::STATUS_OPEN,
            'reported_at' => $now,
        ]);

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $employeeB->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $this->category->id,
            'work_area_id' => $this->workArea->id,
            'title' => 'Laporan Rahasia Karyawan B',
            'location' => 'Gudang B',
            'description' => 'Tidak boleh terlihat oleh Karyawan A.',
            'risk_level' => 'high',
            'status' => HazardReport::STATUS_PENDING,
            'reported_at' => $now,
        ]);

        DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $employeeB->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $this->workArea->id,
            'shift_id' => $this->shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'submitted',
        ]);

        $response = $this->actingAs($employeeA)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            return $data['summary']['hazards'] === 1
                && $data['summary']['inspections'] === 0
                && $data['latest_hazards']->count() === 1
                && $data['latest_inspections']->count() === 0;
        });

        $response->assertSee('Laporan Khusus Karyawan A');
        $response->assertDontSee('Laporan Rahasia Karyawan B');
    }

    /**
     * TC-07: Akses GET /dashboard oleh pengguna tanpa aktivitas bulan ini.
     * Kartu menampilkan angka 0 dan daftar menampilkan empty state.
     */
    public function test_tc_07_user_without_activity_sees_zero_counts_and_empty_state(): void
    {
        $freshEmployee = User::factory()->create([
            'username' => 'karyawan_baru_99',
            'name' => 'Karyawan Baru Kosong',
            'email' => 'baru99@safetrack.local',
            'role' => 'employee',
            'department_id' => $this->opsDept->id,
            'is_active' => true,
        ]);

        $response = $this->actingAs($freshEmployee)->get(route('dashboard'));

        $response->assertOk();
        $response->assertViewHas('dashboardData', function (array $data) {
            return $data['summary']['hazards'] === 0
                && $data['summary']['inspections'] === 0
                && $data['summary']['safety_talks'] === 0
                && $data['sap']['total_points'] === 0
                && $data['latest_hazards']->isEmpty()
                && $data['latest_inspections']->isEmpty();
        });

        $response->assertSee('Belum ada laporan bahaya');
        $response->assertSee('Belum ada inspeksi harian');
    }

    /**
     * TC-08: Akses GET /dashboard tanpa sesi login (Guest).
     * Redirect HTTP 302 ke halaman /login.
     */
    public function test_tc_08_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertStatus(302);
        $response->assertRedirect(route('login'));
    }
}
