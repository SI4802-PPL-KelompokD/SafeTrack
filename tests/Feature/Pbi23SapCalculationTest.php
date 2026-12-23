<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\InspectionQuestion;
use App\Models\KonversiPoinSap;
use App\Models\SafetyTalk;
use App\Models\SapEntry;
use App\Models\SapMonthlySummary;
use App\Models\SapPointRule;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\SapCalculationService;
use Carbon\Carbon;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsSapFixtures;
use Tests\Concerns\RefreshesXamppDatabase;
use Tests\TestCase;

class Pbi23SapCalculationTest extends TestCase
{
    use BuildsSapFixtures;
    use RefreshesXamppDatabase;

    private const PERIOD = ['year' => 2026, 'month' => 12];

    private const ACTION = 'sap.recalculate';

    private const INDEX = 'sap.index';

    protected SapCalculationService $sapService;

    protected User $employeeUser;

    protected Department $opsDept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareEmployees();

        $this->sapService = app(SapCalculationService::class);
        $this->employeeUser = User::where('username', 'karyawan')->first();
        $this->opsDept = Department::where('code', 'OPS')->first();
    }

    /**
     * UC-25: Perhitungan poin SAP otomatis dari 4 sumber kegiatan valid.
     */
    public function test_sap_service_calculates_points_from_all_valid_sources(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        $category = HazardCategory::first() ?? HazardCategory::create([
            'code' => 'GEN',
            'name' => 'Umum',
            'is_active' => true,
        ]);
        $area = WorkArea::first();
        $shift = Shift::first();

        // 1. Buat Hazard Report valid milik karyawan
        $hazard = HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeUser->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $category->id,
            'work_area_id' => $area->id,
            'title' => 'Kabel Terkelupas di Area Mesin',
            'location' => 'Lantai 1 Bengkel',
            'description' => 'Terdapat kabel terkelupas dekat mesin bubut',
            'risk_level' => 'low',
            'status' => 'open',
            'verified_at' => $now,
            'reported_at' => $now,
        ]);

        // 2. Buat Daily Inspection valid
        $inspection = DailyInspection::create([
            'client_request_id' => (string) Str::uuid(),
            'inspector_id' => $this->employeeUser->id,
            'department_id' => $this->opsDept->id,
            'work_area_id' => $area->id,
            'shift_id' => $shift->id,
            'inspection_date' => $now->toDateString(),
            'status' => 'reviewed',
            'reviewed_at' => $now,
        ]);

        // 3. Buat Safety Talk terverifikasi dan karyawan hadir sebagai attendee
        $talk = SafetyTalk::create([
            'client_request_id' => (string) Str::uuid(),
            'created_by' => $this->admin->id,
            'department_id' => $this->opsDept->id,
            'topic' => 'Pentingnya Pemakaian Helm dan APD',
            'content' => 'Materi briefing APD harian.',
            'status' => 'published',
            'held_at' => $now,
            'published_at' => $now,
            'verified_at' => $now,
        ]);
        DB::table('safety_talk_attendees')->insert([
            'safety_talk_id' => $talk->id,
            'user_id' => $this->employeeUser->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 4. Buat Hazard Resolution yang accepted
        $resolution = HazardResolution::create([
            'hazard_report_id' => $hazard->id,
            'submitted_by' => $this->employeeUser->id,
            'department_id' => $this->opsDept->id,
            'client_request_id' => (string) Str::uuid(),
            'description' => 'Kabel sudah diisolasi dan dirapikan.',
            'status' => 'accepted',
            'reviewed_at' => $now,
            'submitted_at' => $now,
        ]);

        // Jalankan perhitungan otomatis UC-25
        $summary = $this->sapService->calculateForUser($this->employeeUser, $now);

        $this->assertInstanceOf(SapMonthlySummary::class, $summary);
        $this->assertEquals($this->employeeUser->id, $summary->user_id);
        $this->assertEquals($periodDate, $summary->period->format('Y-m-01'));
        $this->assertEquals(1, $summary->hazard_count);
        $this->assertEquals(1, $summary->inspection_count);
        $this->assertEquals(1, $summary->safety_talk_count);
        $this->assertEquals(1, $summary->resolution_count);
        $this->assertEquals(4, $summary->total_points);

        // Pastikan ledger sap_entries mencatat 4 baris unik
        $this->assertDatabaseCount('pencapaian', 4);
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->employeeUser->id,
            'activity' => 'hazard_verified',
            'source_id' => $hazard->id,
            'is_void' => false,
        ]);
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->employeeUser->id,
            'activity' => 'inspection_reviewed',
            'source_id' => $inspection->id,
            'is_void' => false,
        ]);
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->employeeUser->id,
            'activity' => 'safety_talk_published',
            'source_id' => $talk->id,
            'is_void' => false,
        ]);
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->employeeUser->id,
            'activity' => 'resolution_accepted',
            'source_id' => $resolution->id,
            'is_void' => false,
        ]);
    }

    /**
     * UC-25: Idempotensi - Perhitungan berulang tidak menduplikasi poin atau baris ledger.
     */
    public function test_sap_calculation_is_idempotent(): void
    {
        $now = Carbon::now();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeUser->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $category->id,
            'work_area_id' => $area->id,
            'title' => 'Tumpahan Oli',
            'location' => 'Lantai 1',
            'description' => 'Oli tumpah',
            'risk_level' => 'low',
            'status' => 'open',
            'verified_at' => $now,
            'reported_at' => $now,
        ]);

        // Hitung pertama kali
        $firstSummary = $this->sapService->calculateForUser($this->employeeUser, $now);
        $this->assertEquals(1, $firstSummary->total_points);
        $this->assertDatabaseCount('pencapaian', 1);

        // Hitung kedua kali (re-run)
        $secondSummary = $this->sapService->calculateForUser($this->employeeUser, $now);
        $this->assertEquals(1, $secondSummary->total_points);
        $this->assertDatabaseCount('pencapaian', 1);
        $this->assertDatabaseCount('history_sap', 1);
    }

    /**
     * UC-26: Karyawan Non-HSE dikonversi menjadi berhak atas reward saat poin mencapai ambang.
     */
    public function test_uc26_non_hse_employee_converted_to_reward_when_points_reach_threshold(): void
    {
        $now = Carbon::now();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Buat aturan konversi reward (UC-27 / PBI-24): Sepeda (ambang 2 poin)
        $aturan = AturanKonversiPoin::factory()
            ->nonHseReward(2, 'Hadiah Sepeda')
            ->create();

        // Karyawan non-HSE memperoleh 2 hazard report (2 poin)
        for ($i = 1; $i <= 2; $i++) {
            HazardReport::create([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $this->employeeUser->id,
                'reporter_department_id' => $this->opsDept->id,
                'category_id' => $category->id,
                'work_area_id' => $area->id,
                'title' => "Hazard Non-HSE {$i}",
                'location' => 'Area Produksi',
                'description' => "Desc {$i}",
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
            ]);
        }

        $summary = $this->sapService->calculateForUser($this->employeeUser, $now);

        $this->assertEquals(2, $summary->total_points);
        $this->assertFalse($summary->is_hse_snapshot);
        $this->assertTrue($summary->reward_eligible); // Tertandai berhak atas reward
        $this->assertNull($summary->target_met); // Non-HSE tidak dikonversi ke target KPI
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $aturan->id,
            'poin_saat_konversi' => 2,
            'ambang_saat_konversi' => 2,
            'keterangan' => 'Hadiah Sepeda',
        ]);
    }

    /**
     * UC-26: Karyawan Non-HSE belum berhak atas reward jika poin belum mencapai ambang (Alur Alternatif 3').
     */
    public function test_uc26_non_hse_employee_not_eligible_when_points_below_threshold(): void
    {
        $now = Carbon::now();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Aturan reward ambang 10 poin
        AturanKonversiPoin::factory()
            ->nonHseReward(10, 'Hadiah Sepeda')
            ->create();

        // Karyawan hanya memiliki 1 poin
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeUser->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $category->id,
            'work_area_id' => $area->id,
            'title' => 'Hazard 1 pt',
            'location' => 'Lantai 1',
            'description' => 'Desc',
            'risk_level' => 'low',
            'status' => 'open',
            'verified_at' => $now,
            'reported_at' => $now,
        ]);

        $summary = $this->sapService->calculateForUser($this->employeeUser, $now);

        $this->assertEquals(1, $summary->total_points);
        $this->assertFalse($summary->reward_eligible); // Belum mencapai ambang 10 poin
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    /**
     * UC-26: Karyawan Non-HSE tidak dikonversi jika belum ada aturan reward aktif (Alur Alternatif 2').
     */
    public function test_uc26_non_hse_employee_no_conversion_when_no_active_rewards(): void
    {
        $now = Carbon::now();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Karyawan memiliki 5 poin, tetapi tabel aturan_konversi_poin kosong
        for ($i = 1; $i <= 5; $i++) {
            HazardReport::create([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $this->employeeUser->id,
                'reporter_department_id' => $this->opsDept->id,
                'category_id' => $category->id,
                'work_area_id' => $area->id,
                'title' => "Hazard {$i}",
                'location' => 'Lantai 1',
                'description' => "Desc {$i}",
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
            ]);
        }

        $summary = $this->sapService->calculateForUser($this->employeeUser, $now);

        $this->assertEquals(5, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    /**
     * UC-26: Karyawan HSE dikonversi menjadi target_met = true saat poin mencapai ambang aturan konversi.
     */
    public function test_uc26_hse_employee_converted_to_target_met_when_points_reach_threshold(): void
    {
        $now = Carbon::now();
        $hseUser = User::where('username', 'hse')->first();
        $hseDept = Department::where('code', 'HSE')->first();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Aturan konversi HSE (PBI-24): target terpenuhi jika mencapai ambang 2 poin
        $aturanHse = AturanKonversiPoin::factory()
            ->hseTarget(2)
            ->create();

        // Karyawan HSE memperoleh 2 hazard report (2 poin)
        for ($i = 1; $i <= 2; $i++) {
            HazardReport::create([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $hseUser->id,
                'reporter_department_id' => $hseDept->id,
                'category_id' => $category->id,
                'work_area_id' => $area->id,
                'title' => "Hazard HSE {$i}",
                'location' => 'Area Kantor',
                'description' => "Desc {$i}",
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
            ]);
        }

        $summary = $this->sapService->calculateForUser($hseUser, $now);

        $this->assertEquals(2, $summary->total_points);
        $this->assertTrue($summary->is_hse_snapshot);
        $this->assertTrue($summary->target_met); // Target KPI terpenuhi (2 >= 2)
        $this->assertFalse($summary->reward_eligible); // HSE tidak dikonversi ke reward barang
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $aturanHse->id,
            'poin_saat_konversi' => 2,
            'ambang_saat_konversi' => 2,
            'keterangan' => 'Target bulanan terpenuhi',
        ]);
    }

    /**
     * UC-26: Karyawan HSE target_met = false jika poin belum mencapai ambang aturan konversi (Alur Alternatif 3').
     */
    public function test_uc26_hse_employee_target_not_met_when_points_below_threshold(): void
    {
        $now = Carbon::now();
        $hseUser = User::where('username', 'hse')->first();
        $hseDept = Department::where('code', 'HSE')->first();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Aturan konversi HSE membutuhkan 10 poin
        AturanKonversiPoin::factory()
            ->hseTarget(10)
            ->create();

        // Karyawan HSE hanya memperoleh 1 hazard report (1 poin)
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $hseUser->id,
            'reporter_department_id' => $hseDept->id,
            'category_id' => $category->id,
            'work_area_id' => $area->id,
            'title' => 'Hazard HSE 1 pt',
            'location' => 'Area Kantor',
            'description' => 'Desc',
            'risk_level' => 'low',
            'status' => 'open',
            'verified_at' => $now,
            'reported_at' => $now,
        ]);

        $summary = $this->sapService->calculateForUser($hseUser, $now);

        $this->assertEquals(1, $summary->total_points);
        $this->assertTrue($summary->is_hse_snapshot);
        $this->assertFalse($summary->target_met); // Target belum terpenuhi (1 < 10)
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    /**
     * UC-26: Karyawan HSE tidak dikonversi jika aturan konversi belum ditetapkan (Alur Alternatif 2').
     * Sistem tidak mengubah target_met menjadi true jika aturan belum ada.
     */
    public function test_uc26_hse_employee_no_conversion_when_rule_not_configured(): void
    {
        $now = Carbon::now();
        $hseUser = User::where('username', 'hse')->first();
        $hseDept = Department::where('code', 'HSE')->first();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Pastikan tidak ada aturan konversi HSE di database
        KonversiPoinSap::query()->delete();
        AturanKonversiPoin::where('kategori', AturanKonversiPoin::KATEGORI_HSE)->delete();

        // Karyawan HSE memperoleh 5 poin
        for ($i = 1; $i <= 5; $i++) {
            HazardReport::create([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $hseUser->id,
                'reporter_department_id' => $hseDept->id,
                'category_id' => $category->id,
                'work_area_id' => $area->id,
                'title' => "Hazard HSE {$i}",
                'location' => 'Area Kantor',
                'description' => "Desc {$i}",
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => $now,
                'reported_at' => $now,
            ]);
        }

        $summary = $this->sapService->calculateForUser($hseUser, $now);

        $this->assertEquals(5, $summary->total_points);
        $this->assertTrue($summary->is_hse_snapshot);
        $this->assertNull($summary->target_met); // Aturan belum ada, target_met tidak diubah jadi true
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    /**
     * UC-28: Admin dapat membuka menu pencapaian SAP.
     */
    public function test_admin_can_access_sap_index(): void
    {
        $response = $this->actingAs($this->admin)->get(route('sap.index'));

        $response->assertStatus(200);
        $response->assertSee('Pencapaian SAP');
        $response->assertSee('Total Poin Terdistribusi');
        $response->assertSee('Hitung Ulang SAP');
    }

    /**
     * UC-28: Karyawan biasa tidak boleh mengakses halaman rekap admin SAP.
     */
    public function test_employee_can_access_own_sap_index(): void
    {
        // Middleware EnsureAdmin menolak akses karyawan dengan 403 Forbidden
        $response = $this->actingAs($this->employeeUser)->get(route('sap.index'));
        $response->assertStatus(403);

        // JSON request juga mengembalikan 403 Forbidden
        $jsonResponse = $this->actingAs($this->employeeUser)->getJson(route('sap.index'));
        $jsonResponse->assertStatus(403);
    }

    /**
     * UC-28: Admin dapat menjalankan hitung ulang SAP (Standard in Process).
     */
    public function test_admin_can_trigger_sap_recalculate(): void
    {
        $now = Carbon::now();
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::first();

        // Beri karyawan satu hazard report
        HazardReport::create([
            'client_request_id' => (string) Str::uuid(),
            'reporter_id' => $this->employeeUser->id,
            'reporter_department_id' => $this->opsDept->id,
            'category_id' => $category->id,
            'work_area_id' => $area->id,
            'title' => 'Bahaya Tes Hitung Ulang',
            'location' => 'Gudang',
            'description' => 'Penumpukan palet',
            'risk_level' => 'low',
            'status' => 'open',
            'verified_at' => $now,
            'reported_at' => $now,
        ]);

        $response = $this->actingAs($this->admin)->post(route('sap.recalculate'), [
            'month' => $now->month,
            'year' => $now->year,
        ]);

        $response->assertRedirect(route('sap.index', [
            'year' => $now->year,
            'month' => $now->month,
        ]));
        $response->assertSessionHas('success');

        // Pastikan rekap bulanan terbuat
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');
        $this->assertDatabaseHas('history_sap', [
            'user_id' => $this->employeeUser->id,
            'period' => $periodDate,
            'hazard_count' => 1,
            'total_points' => 1,
        ]);
    }

    /**
     * Dashboard Karyawan menampilkan poin SAP bulanan hasil perhitungan.
     */
    public function test_employee_dashboard_displays_calculated_sap_points(): void
    {
        $now = Carbon::now();
        $periodDate = $now->copy()->startOfMonth()->format('Y-m-01');

        SapMonthlySummary::create([
            'user_id' => $this->employeeUser->id,
            'period' => $periodDate,
            'department_id' => $this->opsDept->id,
            'is_hse_snapshot' => false,
            'hazard_count' => 3,
            'inspection_count' => 2,
            'resolution_count' => 1,
            'safety_talk_count' => 4,
            'total_points' => 10,
            'target_met' => true,
            'calculated_at' => $now,
        ]);

        $response = $this->actingAs($this->employeeUser)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee('10'); // Total points
        $response->assertSee('Poin SAP K3');
    }

    /**
     * UC-28 Alur Alternatif (3'): Jika terjadi kesalahan sistem saat hitung ulang,
     * sistem menampilkan pesan error dan rekap SAP tetap tidak berubah.
     */
    public function test_sap_recalculate_handles_system_error_gracefully(): void
    {
        $now = Carbon::now();

        // Mock SapCalculationService agar melempar exception
        $mockService = $this->createMock(SapCalculationService::class);
        $mockService->method('recalculateAll')
            ->willThrowException(new RuntimeException('Database disk full / connection timeout'));

        $this->app->instance(SapCalculationService::class, $mockService);

        $response = $this->actingAs($this->admin)->post(route('sap.recalculate'), [
            'month' => $now->month,
            'year' => $now->year,
        ]);

        $response->assertRedirect(route('sap.index', [
            'year' => $now->year,
            'month' => $now->month,
        ]));
        $response->assertSessionHas('error', 'Rekap pencapaian SAP gagal diperbarui. Data tidak berubah, silakan coba lagi.');
    }

    private function refreshSap(int $month = 12): TestResponse
    {
        $period = ['year' => 2026, 'month' => $month];

        return $this->actingAs($this->admin)->post(route(self::ACTION), $period)
            ->assertRedirect(route(self::INDEX, $period));
    }

    public function test_tc01_admin_reads_december_without_recalculating(): void
    {
        $this->fourActivities()->update(['calculated_at' => self::ORIGINAL_TIME]);
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get(route(self::INDEX, self::PERIOD))
            ->assertOk()->assertViewHas('dataError', false)->assertViewHas('totalPoints', 4)
            ->assertViewHas('selectedMonth', 12)->assertViewHas('selectedYear', 2026)
            ->assertSeeText(['Top 3 Karyawan Non-HSE', 'Pencapaian HSE', self::DISPLAY_TIME, 'Hitung Ulang SAP']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc02_four_valid_sources_earn_four_points(): void
    {
        $this->fixtures->fourSources($this->budi, $this->admin);
        $this->assertFourSources();
    }

    public function test_tc03_andi_has_a_zero_summary(): void
    {
        $this->refreshSap()->assertSessionHas('success');
        $this->assertZero($this->andi);
        $this->assertDatabaseMissing('pencapaian', ['user_id' => $this->andi->id]);
    }

    public function test_tc04_only_sari_changes_after_a_new_report(): void
    {
        $this->fourActivities()->update(['calculated_at' => self::ORIGINAL_TIME]);
        $before = $this->summary($this->budi)->getAttributes();
        $this->calculate($this->sari);
        $this->fixtures->report($this->sari);
        $this->assertSame(1, $this->summary($this->sari)->total_points);
        $this->assertSame($before, $this->summary($this->budi)->getAttributes());
        $this->assertDatabaseCount('sap_log_perhitungan', 1);
        $this->assertDatabaseHas('sap_log_perhitungan', [
            'user_id' => $this->sari->id, 'trigger_type' => 'auto_hazard', 'status' => 'success', 'processed_count' => 1,
        ]);
    }

    public function test_tc05_admin_refreshes_all_eight_employees(): void
    {
        $this->fourActivities()->update(['calculated_at' => self::ORIGINAL_TIME]);
        $this->travelTo(Carbon::parse('2026-12-16 03:00:00'));
        $this->refreshSap()->assertSessionHas('success', self::SUCCESS);
        $this->assertSame(8, SapMonthlySummary::where('period', self::DECEMBER)->where('calculated_at', now())->count());
        $this->assertDatabaseMissing('history_sap', ['user_id' => $this->admin->id]);
        $this->assertManualLog();
    }

    public function test_tc06_refresh_recovers_a_missed_inspection(): void
    {
        $id = $this->missedInspection();
        $this->refreshSap()->assertSessionHas('success');
        $this->assertDatabaseHas('history_sap', ['id' => $id, 'inspection_count' => 2, 'total_points' => 5]);
        $this->assertDatabaseCount('pencapaian', 5);
    }

    public function test_tc07_two_refreshes_do_not_duplicate_a_report(): void
    {
        $report = $this->fixtures->report($this->budi);
        foreach ([1, 2] as $attempt) {
            $this->refreshSap()->assertSessionHas('success');
            $this->assertSame(1, $this->summary($this->budi)->total_points);
            $this->assertSame($report->id, SapEntry::sole()->source_id);
        }
    }

    public function test_tc08_last_second_of_october_wib_stays_out_of_november(): void
    {
        $this->fixtures->report($this->budi, '2026-10-31 16:59:59');
        $october = $this->summary($this->budi, self::OCTOBER)->getAttributes();
        $this->fixtures->report($this->budi, '2026-10-31 17:00:00');
        $this->refreshSap(11)->assertSessionHas('success');
        $this->assertSame($october, $this->summary($this->budi, self::OCTOBER)->getAttributes());
        $this->assertSame(1, $this->summary($this->budi, self::NOVEMBER)->total_points);
        $this->assertSame([self::OCTOBER, self::NOVEMBER], SapEntry::orderBy('id')->get()->map(fn (SapEntry $entry): string => $entry->period->toDateString())->all());
    }

    public function test_tc09_draft_talk_does_not_earn_points(): void
    {
        $this->draftTalk();
        $this->calculate($this->budi);
        $this->assertZero($this->budi);
        $this->assertDatabaseCount('pencapaian', 0);
    }

    public function test_tc10_only_accepted_submission_counts_in_november(): void
    {
        $id = $this->reviewSubmissions();
        $this->assertNovemberResolution($id);
        $this->refreshSap()->assertSessionHas('success');
        $this->assertZero($this->budi);
        $this->assertNovemberResolution($id);
    }

    public function test_tc11_empty_january_does_not_create_summaries(): void
    {
        $this->fourActivities();
        $before = $this->snapshot();
        $this->actingAs($this->admin)->get(route(self::INDEX, ['year' => 2025, 'month' => 1]))
            ->assertOk()->assertViewHas('totalPoints', 0)->assertViewHas('lastUpdatedAt', null)
            ->assertSeeText(['belum pernah diperbarui', 'Belum ada kontribusi Non-HSE pada periode ini']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc12_failed_refresh_rolls_back_earlier_employees(): void
    {
        $this->prepareRollback();
        $before = $this->snapshot();
        SapMonthlySummary::updating(function (SapMonthlySummary $row): void {
            if ($row->user_id === $this->sari->id) {
                $this->assertSame(92, $this->summary($this->budi)->total_points);
                throw new RuntimeException('ST27 rollback');
            }
        });
        $this->refreshSap()->assertSessionHas('error', self::FAILURE);
        $this->assertSame($before, $this->snapshot());
        $this->assertManualLog('failed');
    }

    public function test_tc13_automatic_failure_keeps_source_and_old_summary(): void
    {
        $this->fourActivities();
        $before = $this->snapshot();
        $this->assertAutomaticFailure($this->failAutomaticCalculation());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_tc14_concurrent_refresh_is_refused_until_lock_released(): void
    {
        $lock = Cache::lock('sap:refresh:'.self::DECEMBER, 600);
        $this->assertTrue($lock->get());
        try {
            $this->refreshSap()->assertSessionHas('error', 'Rekap SAP untuk periode ini sedang diperbarui.');
            $this->assertDatabaseCount('sap_log_perhitungan', 0);
            $this->assertDatabaseCount('history_sap', 0);
        } finally {
            $lock->release();
        }
        $this->refreshSap()->assertSessionHas('success');
        $this->assertManualLog();
    }

    public function test_tc15_guest_and_employee_cannot_read_or_refresh_admin_data(): void
    {
        $this->fourActivities();
        $before = $this->snapshot();
        $this->get(route(self::INDEX))->assertRedirect(route('login'));
        $this->post(route(self::ACTION), self::PERIOD)->assertRedirect(route('login'));
        $this->actingAs($this->budi)->get(route(self::INDEX))->assertForbidden();
        $this->post(route(self::ACTION), self::PERIOD)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('sap_log_perhitungan', 0);
    }

    public function test_tc16_deleted_report_stays_void_after_refresh(): void
    {
        $report = $this->fixtures->report($this->budi);
        $this->assertSame(1, $this->summary($this->budi)->total_points);
        $entry = SapEntry::sole();
        $this->assertSame($report->id, $entry->source_id);
        $this->assertSame($this->budi->id, $entry->user_id);
        $this->assertSame(1, $entry->points);
        $this->assertFalse($entry->is_void);
        $report->delete();
        $this->assertZero($this->budi);
        $this->refreshSap()->assertSessionHas('success');
        $this->assertZero($this->budi);
        $this->refreshSap()->assertSessionHas('success');
        $this->assertZero($this->budi);
        $this->assertTrue($entry->refresh()->is_void);
        $this->assertDatabaseCount('pencapaian', 1);
        $report->restore();
        $this->assertSame(1, $this->summary($this->budi)->total_points);
        $this->refreshSap()->assertSessionHas('success');
        $this->assertSame(1, $this->summary($this->budi)->total_points);
        $this->assertFalse($entry->refresh()->is_void);
        $this->assertDatabaseCount('pencapaian', 1);
    }

    public function test_tc17_point_weights_are_read_dynamically_from_sap_point_rules_table(): void
    {
        // BEFORE: 4 sumber valid dengan bobot bawaan DB (1, 1, 1, 1) -> total 4 poin.
        $this->fourActivities();
        $this->assertSame([1, 1, 1, 1, 4], array_values($this->summary($this->budi)->only(self::COUNTS)));

        // Ubah bobot poin di tabel sap_point_rules (3 + 2 + 2 + 5 = 12 poin).
        $customWeights = [
            SapCalculationService::ACTIVITY_HAZARD => 3,
            SapCalculationService::ACTIVITY_INSPECTION => 2,
            SapCalculationService::ACTIVITY_SAFETY_TALK => 2,
            SapCalculationService::ACTIVITY_RESOLUTION => 5,
        ];
        $rules = [];
        foreach ($customWeights as $activity => $points) {
            $rules[$activity] = SapPointRule::where('activity', $activity)
                ->where('effective_from', '<=', self::DECEMBER)->orderByDesc('effective_from')->firstOrFail();
            $rules[$activity]->update(['points' => $points]);
        }

        // AFTER 1: Hitung ulang -> jumlah aktivitas tetap 1/1/1/1, tetapi total poin naik 4 -> 12.
        $this->refreshSap()->assertSessionHas('success');
        $this->assertSame([1, 1, 1, 1, 12], array_values($this->summary($this->budi)->only(self::COUNTS)));
        foreach ($customWeights as $activity => $points) {
            $this->assertDatabaseHas('pencapaian', [
                'user_id' => $this->budi->id,
                'activity' => $activity,
                'point_rule_id' => $rules[$activity]->id,
                'points' => $points,
                'is_void' => false,
            ]);
        }

        // AFTER 2: Ubah bobot hazard_verified 3 -> 6 -> total poin naik 12 -> 15.
        $rules[SapCalculationService::ACTIVITY_HAZARD]->update(['points' => 6]);
        $this->refreshSap()->assertSessionHas('success');
        $this->assertSame([1, 1, 1, 1, 15], array_values($this->summary($this->budi)->only(self::COUNTS)));
    }

    public function test_tc18_pbi11_submission_waits_for_pbi14_verification_before_earning_points(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-12-10 10:00:00');
        $hazardAdmin = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $category = HazardCategory::query()->where('is_active', true)->firstOrFail();

        // BEFORE: Belum ada laporan dan poin Budi = 0.
        $this->assertDatabaseCount('pencapaian', 0);
        $this->assertDatabaseCount('history_sap', 0);

        // AKSI 1 (PBI-11): Kirim laporan bahaya -> status pending_verification -> belum dapat poin.
        $clientRequestId = (string) Str::uuid();
        $this->actingAs($this->budi)->post(route('hazards.store'), [
            'client_request_id' => $clientRequestId,
            'title' => 'Pipa bocor jalur operasional ST-27',
            'work_area_id' => null,
            'location' => 'Gudang Barat',
            'description' => 'Pipa pendingin mengalami kebocoran di dekat panel listrik.',
            'category_id' => $category->id,
            'immediate_action' => 'Meletakkan penampung sementara dan memasang barikade.',
            'risk_level' => 'high',
            'photos' => [UploadedFile::fake()->image('pipa-bocor.jpg')],
        ])->assertRedirect();

        $report = HazardReport::where('client_request_id', $clientRequestId)->sole();
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertDatabaseCount('pencapaian', 0);
        $this->assertDatabaseCount('history_sap', 0);

        // AKSI 2 (PBI-14): Admin verifikasi laporan menjadi Open -> otomatis hitung poin dari DB.
        $this->actingAs($hazardAdmin)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_OPEN,
        ])->assertRedirect();

        $this->assertSame([1, 0, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->budi->id,
            'activity' => SapCalculationService::ACTIVITY_HAZARD,
            'source_id' => $report->id,
            'points' => 1,
            'is_void' => false,
        ]);
        $this->assertDatabaseHas('sap_log_perhitungan', [
            'trigger_type' => 'auto_hazard',
            'user_id' => $this->budi->id,
            'status' => 'success',
        ]);
    }

    public function test_tc19_employee_earns_one_point_at_submission_and_review_does_not_duplicate_it(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $area = WorkArea::where('name', 'PIT/Front Loading')->firstOrFail();
        $shift = Shift::where('code', 'PAGI')->firstOrFail();
        $hseDept = Department::where('code', 'HSE')->firstOrFail();
        $answers = InspectionQuestion::whereBelongsTo($area)->activeOrdered()->get()
            ->map(fn (InspectionQuestion $q): array => ['question_id' => (string) $q->id, 'answer' => 'yes'])
            ->all();
        $payload = [
            'work_area_id' => $area->id,
            'shift_id' => $shift->id,
            'pic_department_id' => $hseDept->id,
            'inspection_date' => '2026-12-10',
            'answers' => $answers,
        ];

        // Admin/Super Admin ditolak 403 saat mencoba mengisi inspeksi harian.
        $this->actingAs($this->admin)->get(route('daily-inspections.create'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('daily-inspections.store'), $payload)->assertForbidden();

        $this->assertDatabaseCount('pencapaian', 0);
        $this->actingAs($this->budi)->post(route('daily-inspections.store'), $payload)
            ->assertRedirect(route('daily-inspections.index'));
        $inspection = DailyInspection::where('inspector_id', $this->budi->id)->latest('id')->firstOrFail();
        $this->assertSame('submitted', $inspection->status);
        $this->assertDatabaseCount('inspection_answer', 5);
        $entry = SapEntry::sole();
        $this->assertSame($inspection->id, $entry->source_id);
        $this->assertSame($this->budi->id, $entry->user_id);
        $this->assertSame([0, 1, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));

        $this->actingAs($this->admin)->patch(route('daily-inspections.review.update', $inspection), [
            'department_id' => $this->opsDept->id,
            'review_notes' => 'Hasil inspeksi harian sudah direview dan sesuai standar keselamatan.',
        ])->assertRedirect(route('daily-inspections.show', $inspection));

        $this->assertSame('closed', $inspection->fresh()->status);
        $this->assertSame($entry->id, SapEntry::sole()->id);
        $this->assertSame([0, 1, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->assertDatabaseHas('pencapaian', [
            'user_id' => $this->budi->id,
            'activity' => SapCalculationService::ACTIVITY_INSPECTION,
            'source_id' => $inspection->id,
            'points' => 1,
            'is_void' => false,
        ]);
        $this->assertDatabaseHas('sap_log_perhitungan', [
            'trigger_type' => 'auto_inspection',
            'user_id' => $this->budi->id,
            'status' => 'success',
        ]);
    }
}
