<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\SapCalculationService;
use App\Services\SapConversionService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class KonversiPoinSapFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected SapConversionService $conversionService;

    protected SapCalculationService $calculationService;

    protected User $nonHseEmployee;

    protected User $hseEmployee;

    protected Department $nonHseDepartment;

    protected Department $hseDepartment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoSeeder::class);

        $this->conversionService = app(SapConversionService::class);
        $this->calculationService = app(SapCalculationService::class);
        $this->nonHseDepartment = Department::where('code', 'OPS')->firstOrFail();
        $this->hseDepartment = Department::where('code', 'HSE')->firstOrFail();
        $this->nonHseEmployee = User::where('username', 'karyawan')->firstOrFail();
        $this->hseEmployee = User::where('username', 'hse')->firstOrFail();
    }

    public function test_tc01_non_hse_reaches_exact_threshold_and_creates_reward_conversion_record(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
        ]);
        $this->assertTrue($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc02_non_hse_exceeding_threshold_creates_reward_conversion_record(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 14);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 14,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
        ]);
        $this->assertTrue($summary->fresh()->reward_eligible);
    }

    public function test_tc03_hse_reaches_exact_threshold_and_marks_monthly_target_met(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->hseTarget(10)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Target bulanan terpenuhi',
        ]);
        $this->assertTrue($summary->fresh()->target_met);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc04_non_hse_meeting_multiple_thresholds_creates_separate_conversion_records(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 30);
        $ruleTen = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $ruleTwentyFive = AturanKonversiPoin::factory()->nonHseReward(25, 'Reward lanjutan')->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(2, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 2);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $ruleTen->id,
            'poin_saat_konversi' => 30,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
        ]);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $ruleTwentyFive->id,
            'poin_saat_konversi' => 30,
            'ambang_saat_konversi' => 25,
            'keterangan' => 'Reward lanjutan',
        ]);
    }

    public function test_tc05_repeated_conversion_in_same_period_does_not_create_duplicate_records(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();

        $this->conversionService->convert($summary);
        $this->travel(5)->minutes();
        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
        ]);
    }

    public function test_tc06_recalculation_lowering_points_below_threshold_revokes_conversion_record(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 12);
        AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $this->conversionService->convert($summary);
        $this->assertDatabaseCount('konversi_poin_sap', 1);

        $summary->update(['total_points' => 8]);
        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc07_points_below_threshold_creates_no_conversion_record(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 9);
        AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc08_no_conversion_rules_configured_causes_no_conversion_and_no_error(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc09_inactive_conversion_rule_is_ignored(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->nonaktif()->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc10_non_hse_employee_does_not_receive_hse_target_rule(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->hseTarget(10)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertNull($summary->fresh()->target_met);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc11_hse_employee_does_not_receive_non_hse_reward_rule(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc12_conversion_save_failure_rolls_back_logs_error_and_preserves_sap_points(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $category = HazardCategory::first() ?? HazardCategory::create(['code' => 'GEN', 'name' => 'Umum', 'is_active' => true]);
        $area = WorkArea::firstOrFail();

        HazardReport::withoutEvents(function () use ($category, $area): void {
            HazardReport::create([
                'client_request_id' => (string) Str::uuid(),
                'reporter_id' => $this->nonHseEmployee->id,
                'reporter_department_id' => $this->nonHseDepartment->id,
                'category_id' => $category->id,
                'work_area_id' => $area->id,
                'title' => 'Laporan Valid Sebelum Simulasi Error',
                'location' => 'Gudang',
                'description' => 'Temuan valid 1 poin',
                'risk_level' => 'low',
                'status' => 'open',
                'verified_at' => now(),
                'reported_at' => now(),
            ]);
        });

        AturanKonversiPoin::factory()->nonHseReward(1, 'Sepeda')->create();
        Log::spy();

        KonversiPoinSap::creating(function (): void {
            throw new RuntimeException('Simulasi gagal menyimpan hasil konversi.');
        });

        try {
            $summary = $this->calculationService->calculateForUser($this->nonHseEmployee, now());
        } finally {
            KonversiPoinSap::flushEventListeners();
        }

        $this->assertDatabaseCount('history_sap', 1);
        $this->assertSame(1, $summary->fresh()->total_points);
        $this->assertFalse($summary->fresh()->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_tc12b_partial_multi_reward_failure_rolls_back_entire_conversion_keeping_prior_state(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $ruleOne = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $this->conversionService->convert($summary);
        $this->assertDatabaseCount('konversi_poin_sap', 1);

        // Naikkan poin dan tambah aturan baru ambang 20, lalu simulasikan kegagalan saat insert aturan kedua
        $summary->update(['total_points' => 25]);
        $ruleTwo = AturanKonversiPoin::factory()->nonHseReward(20, 'Helm')->create();
        $ruleThree = AturanKonversiPoin::factory()->nonHseReward(25, 'Jaket')->create();
        Log::spy();

        KonversiPoinSap::creating(function (KonversiPoinSap $record) use ($ruleThree): void {
            if ($record->aturan_konversi_id === $ruleThree->id) {
                throw new RuntimeException('Simulasi error di baris konversi ketiga.');
            }
        });

        try {
            $this->conversionService->convert($summary);
        } finally {
            KonversiPoinSap::flushEventListeners();
        }

        // Aturan ke-2 ikut di-rollback bersama transaksi konversi; catatan awal (aturan 1) tetap terjaga, poin tetap 25
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->assertDatabaseHas('konversi_poin_sap', ['aturan_konversi_id' => $ruleOne->id]);
        $this->assertDatabaseMissing('konversi_poin_sap', ['aturan_konversi_id' => $ruleTwo->id]);
        $this->assertDatabaseMissing('konversi_poin_sap', ['aturan_konversi_id' => $ruleThree->id]);
        $this->assertSame(25, $summary->fresh()->total_points);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_historical_snapshot_remains_unchanged_when_conversion_rule_is_edited(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 12);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $this->conversionService->convert($summary);

        $rule->update(['ambang_poin' => 20, 'nama_reward' => 'Sepeda Lipat']);

        $this->assertDatabaseHas('konversi_poin_sap', [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 12,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
        ]);
    }

    public function test_tc14_unauthenticated_and_cross_employee_conversion_access_boundaries(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $otherEmployee = User::factory()->create([
            'name' => 'Karyawan Lain',
            'department_id' => $this->nonHseDepartment->id,
            'role' => 'employee',
            'is_active' => true,
        ]);

        $summaryA = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $summaryB = $this->createRekapSap($otherEmployee, $this->nonHseDepartment, 25);

        $ruleSepeda = AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        $ruleMotor = AturanKonversiPoin::factory()->nonHseReward(25, 'Motor Mini')->create();

        KonversiPoinSap::create([
            'rekap_sap_id' => $summaryA->id,
            'aturan_konversi_id' => $ruleSepeda->id,
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => 'Sepeda',
            'dikonversi_at' => now(),
        ]);
        KonversiPoinSap::create([
            'rekap_sap_id' => $summaryB->id,
            'aturan_konversi_id' => $ruleMotor->id,
            'poin_saat_konversi' => 25,
            'ambang_saat_konversi' => 25,
            'keterangan' => 'Motor Mini',
            'dikonversi_at' => now(),
        ]);

        // Guest dialihkan ke login dan API menolak 401
        $this->get(route('sap.index'))->assertRedirect(route('login'));
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->getJson(route('api.sap.summary'))->assertUnauthorized();

        // Karyawan ditolak masuk menu Admin SAP (403)
        $this->actingAs($this->nonHseEmployee)->get(route('sap.index'))->assertForbidden();

        // Karyawan A hanya melihat hasil konversi miliknya sendiri di dashboard & API, tidak melihat milik Karyawan B maupun menu Pencapaian SAP di sidebar
        $dashboardResponse = $this->actingAs($this->nonHseEmployee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sepeda (10 pts)')
            ->assertDontSee('Karyawan Lain')
            ->assertDontSee('Motor Mini (25 pts)')
            ->assertDontSee('Pencapaian SAP Organisasi')
            ->assertDontSee('Khusus admin');

        $html = $dashboardResponse->getContent();
        $this->assertSame(1, preg_match('/<article\b[^>]*data-stat-card="sap"[^>]*>(.*?)<\/article>/s', $html, $statCardMatches));
        $this->assertStringContainsString('Sepeda (10 pts)', $statCardMatches[1]);
        $this->assertStringNotContainsString('Motor Mini', $statCardMatches[1]);

        $this->assertSame(1, preg_match('/data-sap-conversions[^>]*>(.*?)<\/div>/s', $html, $conversionsMatches));
        $this->assertStringContainsString('Sepeda (10 pts)', $conversionsMatches[1]);
        $this->assertStringNotContainsString('Motor Mini', $conversionsMatches[1]);

        $matchedSidebar = preg_match(
            '/<aside\b[^>]*id="dashboardSidebar"[^>]*>(.*?)<\/aside>/s',
            $html,
            $sidebarMatches
        );
        $this->assertSame(1, $matchedSidebar);
        $this->assertStringNotContainsString('href="'.route('sap.index').'"', $sidebarMatches[1]);
        $this->assertStringNotContainsString('href="'.route('sap.index', [], false).'"', $sidebarMatches[1]);
        $this->assertStringContainsString(route('sap.mine'), $sidebarMatches[1]);
        $this->assertStringNotContainsString('Aturan Konversi Poin dan Reward', $sidebarMatches[1]);

        $tokenA = $this->nonHseEmployee->createToken('test-token')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$tokenA)
            ->getJson(route('api.sap.summary', ['year' => 2026, 'month' => 12]))
            ->assertOk()
            ->assertJsonPath('data.conversion.reward.name', 'Sepeda')
            ->assertJsonMissing(['keterangan' => 'Motor Mini']);
    }

    public function test_tc13_dashboard_displays_hse_and_non_hse_conversions_from_pbi24_tables(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $nonHseSummary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 30);
        $hseSummary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 12);

        AturanKonversiPoin::factory()->nonHseReward(10, 'Sepeda')->create();
        AturanKonversiPoin::factory()->nonHseReward(25, 'Voucher Belanja')->create();
        AturanKonversiPoin::factory()->nonHseReward(50, 'Jaket K3')->create();
        AturanKonversiPoin::factory()->hseTarget(10)->create();

        $this->conversionService->convert($nonHseSummary);
        $this->conversionService->convert($hseSummary);

        $this->actingAs($this->nonHseEmployee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Hak Reward K3')
            ->assertSee('Sepeda (10 pts)')
            ->assertSee('Voucher Belanja (25 pts)')
            ->assertSee('Menuju: Jaket K3')
            ->assertSee('30 / 50 poin')
            ->assertDontSee('🎁')
            ->assertDontSee('Khusus admin');

        $this->actingAs($this->hseEmployee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Target K3 (HSE)')
            ->assertSee('Target bulanan terpenuhi')
            ->assertSee('Ambang 10 pts (tercapai pada 12 pts)')
            ->assertDontSee('🎁')
            ->assertDontSee('Khusus admin');

        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('dashboardData', fn (array $data): bool => $data['sap']['target_met_count'] === 1
                && $data['sap']['reward_eligible_count'] === 1);
    }

    private function createRekapSap(User $user, Department $department, int $totalPoints): SapMonthlySummary
    {
        return SapMonthlySummary::create([
            'user_id' => $user->id,
            'period' => now()->startOfMonth()->format('Y-m-01'),
            'department_id' => $department->id,
            'is_hse_snapshot' => (bool) $department->is_hse,
            'hazard_count' => $totalPoints,
            'inspection_count' => 0,
            'resolution_count' => 0,
            'safety_talk_count' => 0,
            'total_points' => $totalPoints,
            'target_met' => null,
            'reward_eligible' => false,
            'calculated_at' => now(),
        ]);
    }
}
