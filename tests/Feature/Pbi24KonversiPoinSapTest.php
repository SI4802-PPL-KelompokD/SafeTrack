<?php

namespace Tests\Feature;

use App\Models\AturanKonversiPoin;
use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\KonversiPoinSap;
use App\Models\Reward;
use App\Models\SapMonthlySummary;
use App\Models\SapPointRule;
use App\Models\SapTarget;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\SapCalculationService;
use App\Services\SapConversionService;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi24DuskSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RefreshesXamppDatabase;
use Tests\TestCase;

class Pbi24KonversiPoinSapTest extends TestCase
{
    use RefreshesXamppDatabase;

    private const CONVERSIONS = 'konversi_poin_sap';

    private const BIKE = 'Sepeda';

    private const VOUCHER = Pbi24DuskSeeder::VOUCHER;

    private const OTHER_REWARD = 'Motor Mini';

    private const TARGET_MET = 'Target bulanan terpenuhi';

    protected SapConversionService $conversionService;

    protected SapCalculationService $calculationService;

    protected User $nonHseEmployee;

    protected User $hseEmployee;

    protected Department $nonHseDepartment;

    protected Department $hseDepartment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-03 10:00:00');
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
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
        $this->assertTrue($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc02_non_hse_exceeding_threshold_creates_reward_conversion_record(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 14);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 14,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
        $this->assertTrue($summary->fresh()->reward_eligible);
    }

    public function test_tc03_hse_reaches_exact_threshold_and_marks_monthly_target_met(): void
    {
        $summary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->hseTarget(10)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(1, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::TARGET_MET,
        ]);
        $this->assertTrue($summary->fresh()->target_met);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc04_non_hse_meeting_multiple_thresholds_creates_separate_conversion_records(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 30);
        $ruleTen = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        $ruleTwentyFive = AturanKonversiPoin::factory()->nonHseReward(25, self::VOUCHER)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(2, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 2);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $ruleTen->id,
            'poin_saat_konversi' => 30,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $ruleTwentyFive->id,
            'poin_saat_konversi' => 30,
            'ambang_saat_konversi' => 25,
            'keterangan' => self::VOUCHER,
        ]);
    }

    public function test_tc05_repeated_conversion_in_same_period_does_not_create_duplicate_records(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();

        $original = $this->conversionService->convert($summary)->sole()->getAttributes();
        $this->travel(5)->minutes();
        $results = $this->conversionService->convert($summary);
        $this->assertSame($original, $results->sole()->getAttributes());

        $this->assertCount(1, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
        ]);
    }

    public function test_tc06_recalculation_lowering_points_below_threshold_revokes_conversion_record(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 12);
        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        $this->conversionService->convert($summary);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);

        $summary->update(['hazard_count' => 8, 'total_points' => 8]);
        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc07_points_below_threshold_creates_no_conversion_record(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 9);
        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc08_no_conversion_rules_configured_causes_no_conversion_and_no_error(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc09_inactive_conversion_rule_is_ignored(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->nonaktif()->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc10_non_hse_employee_does_not_receive_hse_target_rule(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->hseTarget(10)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertNull($summary->fresh()->target_met);
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc11_hse_employee_does_not_receive_non_hse_reward_rule(): void
    {
        $summary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();

        $results = $this->conversionService->convert($summary);

        $this->assertCount(0, $results);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
        $this->assertNull($summary->fresh()->target_met);
    }

    public function test_tc12_conversion_save_failure_rolls_back_logs_error_and_preserves_sap_points(): void
    {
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

        AturanKonversiPoin::factory()->nonHseReward(1, self::BIKE)->create();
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
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_tc12b_partial_multi_reward_failure_rolls_back_entire_conversion_keeping_prior_state(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $ruleOne = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        $this->conversionService->convert($summary);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);

        // Naikkan poin dan tambah aturan baru ambang 20, lalu simulasikan kegagalan saat insert aturan kedua
        $summary->update(['hazard_count' => 22, 'total_points' => 25]);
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
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, ['aturan_konversi_id' => $ruleOne->id]);
        $this->assertDatabaseMissing(self::CONVERSIONS, ['aturan_konversi_id' => $ruleTwo->id]);
        $this->assertDatabaseMissing(self::CONVERSIONS, ['aturan_konversi_id' => $ruleThree->id]);
        $this->assertSame(25, $summary->fresh()->total_points);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_tc05_historical_snapshot_remains_unchanged_when_conversion_rule_is_edited(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 12);
        $rule = AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        $this->conversionService->convert($summary);

        $rule->update(['ambang_poin' => 20, 'nama_reward' => 'Sepeda Lipat']);

        $this->assertDatabaseHas(self::CONVERSIONS, [
            'rekap_sap_id' => $summary->id,
            'aturan_konversi_id' => $rule->id,
            'poin_saat_konversi' => 12,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
    }

    public function test_tc14_unauthenticated_and_cross_employee_conversion_access_boundaries(): void
    {
        $otherEmployee = User::factory()->create([
            'name' => 'Karyawan Lain',
            'department_id' => $this->nonHseDepartment->id,
            'role' => 'employee',
            'is_active' => true,
        ]);

        $summaryA = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $summaryB = $this->createRekapSap($otherEmployee, $this->nonHseDepartment, 25);

        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        AturanKonversiPoin::factory()->nonHseReward(25, self::OTHER_REWARD)->create();
        $this->conversionService->convert($summaryA);
        $this->conversionService->convert($summaryB);
        $this->assertDatabaseCount(self::CONVERSIONS, 3);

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
        $this->assertStringNotContainsString(self::OTHER_REWARD, $statCardMatches[1]);

        $this->assertSame(1, preg_match('/data-sap-conversions[^>]*>(.*?)<\/div>/s', $html, $conversionsMatches));
        $this->assertStringContainsString('Sepeda (10 pts)', $conversionsMatches[1]);
        $this->assertStringNotContainsString(self::OTHER_REWARD, $conversionsMatches[1]);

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
            ->assertJsonPath('data.conversion.reward.name', self::BIKE)
            ->assertJsonMissing(['keterangan' => self::OTHER_REWARD]);
    }

    public function test_tc13_dashboard_displays_hse_and_non_hse_conversions_from_pbi24_tables(): void
    {
        $nonHseSummary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 30);
        $hseSummary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 12);
        SapTarget::create([
            'user_id' => $this->hseEmployee->id, 'period' => $hseSummary->period,
            'activity' => SapCalculationService::ACTIVITY_HAZARD, 'target_count' => 15,
            'created_by' => User::where('username', 'admin')->sole()->id,
        ]);

        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        AturanKonversiPoin::factory()->nonHseReward(25, self::VOUCHER)->create();
        AturanKonversiPoin::factory()->nonHseReward(50, 'Jaket K3')->create();
        AturanKonversiPoin::factory()->hseTarget(10)->create();

        $this->conversionService->convert($nonHseSummary);
        $this->conversionService->convert($hseSummary);

        $this->actingAs($this->nonHseEmployee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Hak Reward K3')
            ->assertSee('Sepeda (10 pts)')
            ->assertSee(self::VOUCHER.' (25 pts)')
            ->assertSee('Menuju: Jaket K3')
            ->assertSee('30 / 50 poin')
            ->assertDontSee('🎁')
            ->assertDontSee('Khusus admin');

        $this->actingAs($this->hseEmployee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Target K3 (HSE)')
            ->assertSee(self::TARGET_MET)
            ->assertSee('Ambang 10 pts (tercapai pada 12 pts)')
            ->assertSee('12 / 15 (80%)')
            ->assertDontSee('🎁')
            ->assertDontSee('Khusus admin');

        $admin = User::where('username', 'admin')->firstOrFail();
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('dashboardData', fn (array $data): bool => $data['sap']['target_met_count'] === 1
                && $data['sap']['reward_eligible_count'] === 1);
    }

    public function test_tc06_only_the_reward_above_the_corrected_total_is_revoked(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 30);
        AturanKonversiPoin::factory()->nonHseReward()->create();
        AturanKonversiPoin::factory()->nonHseReward(25, self::VOUCHER)->create();
        $old = $this->conversionService->convert($summary)->first()->getAttributes();
        $summary->fresh()->update(['hazard_count' => 2, 'total_points' => 12]);

        $results = $this->conversionService->convert($summary);

        $this->assertSame($old, $results->sole()->getAttributes());
        $this->assertSame(12, $summary->total_points);
        $this->assertTrue($summary->reward_eligible);
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
    }

    public function test_tc08_meeting_activity_targets_alone_does_not_grant_the_hse_conversion(): void
    {
        $summary = $this->createRekapSap($this->hseEmployee, $this->hseDepartment, 10);
        SapTarget::create([
            'user_id' => $this->hseEmployee->id,
            'period' => $summary->period,
            'activity' => SapCalculationService::ACTIVITY_HAZARD,
            'target_count' => 1,
            'created_by' => User::where('username', 'admin')->sole()->id,
        ]);

        $this->conversionService->convert($summary);

        $this->actingAs($this->hseEmployee)->get(route('dashboard'))->assertOk()
            ->assertViewHas('dashboardData', fn (array $data): bool => $data['sap']['target_met'] === null
                && $data['sap']['targets'][0]['percent'] === 100)
            ->assertDontSeeText(self::TARGET_MET);
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
    }

    public function test_tc09_no_active_rule_preserves_an_existing_conversion_until_recalculation_with_active_rules(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 12);
        $rule = AturanKonversiPoin::factory()->nonHseReward()->create();
        $previous = $this->conversionService->convert($summary)->sole()->getAttributes();
        $rule->update(['aktif' => false, 'ambang_poin' => 20]);

        $this->assertSame($previous, $this->conversionService->convert($summary)->sole()->getAttributes());
        AturanKonversiPoin::factory()->nonHseReward(25, self::VOUCHER)->create();
        $this->assertSame($previous, $this->conversionService->convert($summary)->sole()->getAttributes());
        $summary->update(['hazard_count' => 9, 'total_points' => 9]);
        $this->assertCount(0, $this->conversionService->convert($summary));
        $this->assertFalse($summary->fresh()->reward_eligible);
    }

    public function test_tc11_department_change_does_not_turn_an_old_reward_into_an_hse_target(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward()->create();
        $this->conversionService->convert($summary);
        $this->nonHseEmployee->update(['department_id' => $this->hseDepartment->id]);
        $summary->update(['department_id' => $this->hseDepartment->id, 'is_hse_snapshot' => true]);
        $this->conversionService->convert($summary);

        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->actingAs($this->nonHseEmployee->fresh())->get(route('dashboard'))
            ->assertOk()->assertViewHas('dashboardData', fn (array $data): bool => $data['sap']['target_met'] === null
                && $data['sap']['conversions']->isEmpty())
            ->assertDontSeeText(self::TARGET_MET);
        $this->getJson(route('api.sap.summary'))->assertOk()
            ->assertJsonPath('data.conversion.target_met', null)
            ->assertJsonPath('data.conversion.reward', null)
            ->assertJsonCount(0, 'data.conversion.items');
        $this->assertSame(0, SapMonthlySummary::hseTargetMet()->count());
        $this->assertSame(0, SapMonthlySummary::rewardEligible()->count());

        AturanKonversiPoin::factory()->hseTarget()->create();
        $this->assertSame(self::TARGET_MET, $this->conversionService->convert($summary)->sole()->keterangan);
        $this->assertTrue($summary->target_met);
        $this->assertFalse($summary->reward_eligible);
    }

    public function test_tc12_failed_conversion_read_does_not_abort_the_points_transaction(): void
    {
        $employee = $this->nonHseEmployee;
        HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->create(['reporter_id' => $employee->id]));
        AturanKonversiPoin::factory()->nonHseReward(1)->create();
        Log::spy();
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'select ') && str_contains($sql, self::CONVERSIONS)) {
                throw new RuntimeException('Riwayat konversi tidak dapat dibaca.');
            }
        });

        $summary = $this->calculationService->calculateForUser($employee, now());

        $this->assertSame(1, $summary->fresh()->total_points);
        $this->assertFalse($summary->fresh()->reward_eligible);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'Riwayat konversi tidak dapat dibaca.') && $context['rekap_sap_id'] === $summary->id);
    }

    public function test_tc12_cancelled_status_write_rolls_back_the_reward(): void
    {
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        AturanKonversiPoin::factory()->nonHseReward()->create();
        Log::spy();
        SapMonthlySummary::updating(static fn (SapMonthlySummary $row): bool => ! $row->reward_eligible);

        $this->assertCount(0, $this->conversionService->convert($summary));
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse($summary->fresh()->reward_eligible);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_tc01_an_automatic_point_update_earns_a_reward_only_for_the_matching_month(): void
    {
        AturanKonversiPoin::factory()->nonHseReward()->create();
        $reporter = ['reporter_id' => $this->nonHseEmployee->id];
        HazardReport::factory()->open()->create($reporter + ['reported_at' => '2026-11-30 16:59:59']);
        HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->count(9)->create($reporter));
        HazardReport::factory()->open()->create($reporter);

        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-11-01', 1, false));
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 10, true));
        $conversion = KonversiPoinSap::sole();
        $this->assertSame(self::BIKE, $conversion->keterangan);
        $this->assertSame('2026-12-01', $conversion->rekapSap->period->toDateString());
    }

    /** @return array{user_id:int,period:string,total_points:int,reward_eligible:bool} */
    private function expectedMonthlySummary(string $period, int $points, bool $eligible): array
    {
        return ['user_id' => $this->nonHseEmployee->id, 'period' => $period, 'total_points' => $points, 'reward_eligible' => $eligible];
    }

    public function test_tc13_admin_sees_reward_recipient_outside_the_top_three(): void
    {
        AturanKonversiPoin::factory()->nonHseReward()->create();
        $summary = $this->createRekapSap($this->nonHseEmployee, $this->nonHseDepartment, 10);
        $this->conversionService->convert($summary);
        foreach ([11, 12, 13] as $points) {
            $user = User::factory()->create(['department_id' => $this->nonHseDepartment->id]);
            $this->conversionService->convert($this->createRekapSap($user, $this->nonHseDepartment, $points));
        }

        $admin = User::where('username', 'admin')->sole();
        $this->actingAs($admin)->get(route('sap.index'))->assertOk()
            ->assertViewHas('summaries', fn (Collection $rows): bool => $rows->count() === 3 && ! $rows->contains($summary))
            ->assertViewHas('conversionRecords', fn (Collection $records): bool => $records->count() === 4
                && $records->contains('rekap_sap_id', $summary->id))
            ->assertSeeText($this->nonHseEmployee->name);
    }

    public function test_tc15_pbi22_rule_threshold_changes_affect_conversion_on_recalculate(): void
    {
        $admin = User::where('username', 'admin')->sole();
        $period = ['year' => 2026, 'month' => 12];
        HazardReport::withoutEvents(function (): void {
            HazardReport::factory()->open()->count(12)->create(['reporter_id' => $this->nonHseEmployee->id]);
            HazardReport::factory()->open()->count(10)->create(['reporter_id' => $this->hseEmployee->id]);
        });

        // BEFORE: Belum ada aturan dari form #ST-26 (PBI-22) -> tidak ada konversi.
        $this->actingAs($admin)->post(route('sap.recalculate'), $period)->assertRedirect();
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse(SapMonthlySummary::where('user_id', $this->nonHseEmployee->id)->sole()->reward_eligible);
        $this->assertNull(SapMonthlySummary::where('user_id', $this->hseEmployee->id)->sole()->target_met);

        // INPUT ATURAN VIA ENDPOINT #ST-26: Reward Non-HSE = 10 & Target HSE = 10.
        $rewardId = $this->actingAs($admin)
            ->postJson(route('sap.aturan-konversi.reward.store'), ['name' => self::BIKE, 'required_points' => 10])
            ->assertCreated()
            ->json('data.id');
        $targetId = $this->actingAs($admin)
            ->postJson(route('sap.aturan-konversi.target-hse.store'), ['ambang_poin' => 10])
            ->assertCreated()
            ->json('data.id');

        // AFTER 1: Hitung ulang -> keduanya terbit sesuai aturan dari #ST-26.
        $this->actingAs($admin)->post(route('sap.recalculate'), $period)->assertRedirect();
        $this->assertDatabaseCount(self::CONVERSIONS, 2);
        $this->assertTrue(SapMonthlySummary::where('user_id', $this->nonHseEmployee->id)->sole()->reward_eligible);
        $this->assertTrue(SapMonthlySummary::where('user_id', $this->hseEmployee->id)->sole()->target_met);

        // PERUBAHAN ANGKA NAIK VIA #ST-26: Reward 10 -> 15 (> 12 pts) & HSE 10 -> 15 (> 10 pts).
        $this->actingAs($admin)
            ->putJson(route('sap.aturan-konversi.reward.update', $rewardId), ['name' => self::BIKE, 'required_points' => 15])
            ->assertOk();
        $this->actingAs($admin)
            ->putJson(route('sap.aturan-konversi.target-hse.update', $targetId), ['ambang_poin' => 15])
            ->assertOk();

        // AFTER 2: Hitung ulang -> keduanya tercabut karena poin < ambang baru.
        $this->actingAs($admin)->post(route('sap.recalculate'), $period)->assertRedirect();
        $this->assertDatabaseCount(self::CONVERSIONS, 0);
        $this->assertFalse(SapMonthlySummary::where('user_id', $this->nonHseEmployee->id)->sole()->reward_eligible);
        $this->assertFalse(SapMonthlySummary::where('user_id', $this->hseEmployee->id)->sole()->target_met);

        // PERUBAHAN ANGKA TURUN VIA #ST-26: Reward 15 -> 12 (== 12 pts).
        $this->actingAs($admin)
            ->putJson(route('sap.aturan-konversi.reward.update', $rewardId), ['name' => self::BIKE, 'required_points' => 12])
            ->assertOk();
        $this->actingAs($admin)->post(route('sap.recalculate'), $period)->assertRedirect();

        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'aturan_konversi_id' => Reward::findOrFail($rewardId)->aturanKonversi()->sole()->id,
            'poin_saat_konversi' => 12,
            'ambang_saat_konversi' => 12,
            'keterangan' => self::BIKE,
        ]);
        $this->assertTrue(SapMonthlySummary::where('user_id', $this->nonHseEmployee->id)->sole()->reward_eligible);
    }

    public function test_tc16_pbi11_hazard_submission_and_pbi14_verification_trigger_sap_conversion(): void
    {
        Storage::fake('local');
        $admin = User::where('username', 'admin')->sole();
        $hazardAdmin = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $category = HazardCategory::query()->where('is_active', true)->firstOrFail();

        $this->actingAs($admin)
            ->postJson(route('sap.aturan-konversi.reward.store'), ['name' => self::BIKE, 'required_points' => 10])
            ->assertCreated();

        // BEFORE: 9 laporan valid -> 9 pts (< 10), belum dapat reward.
        HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->count(9)->create([
            'reporter_id' => $this->nonHseEmployee->id,
        ]));
        $this->calculationService->calculateForUser($this->nonHseEmployee);
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 9, false));
        $this->assertDatabaseCount(self::CONVERSIONS, 0);

        // AKSI 1 (PBI-11): Karyawan kirim laporan ke-10 -> status pending_verification -> poin TETAP 9.
        $clientRequestId = (string) Str::uuid();
        $this->actingAs($this->nonHseEmployee)->post(route('hazards.store'), [
            'client_request_id' => $clientRequestId,
            'title' => 'Tumpahan oli jalur produksi TC-16',
            'work_area_id' => null,
            'location' => 'Line A',
            'description' => 'Tumpahan oli licin di jalur pejalan kaki area produksi.',
            'category_id' => $category->id,
            'immediate_action' => 'Memasang garis pembatas sementara.',
            'risk_level' => 'medium',
            'photos' => [UploadedFile::fake()->image('bukti-tc16.jpg')],
        ])->assertRedirect();

        $report = HazardReport::where('client_request_id', $clientRequestId)->sole();
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 9, false));
        $this->assertDatabaseCount(self::CONVERSIONS, 0);

        // AKSI 2 (PBI-14): Admin verifikasi laporan menjadi Open -> poin otomatis 9 -> 10 & reward terbit.
        $this->actingAs($hazardAdmin)->patch(route('hazards.status.update', $report), [
            'status' => HazardReport::STATUS_OPEN,
        ])->assertRedirect();

        $this->assertSame(HazardReport::STATUS_OPEN, $report->fresh()->status);
        $this->assertNotNull($report->fresh()->verified_at);
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 10, true));
        $this->assertDatabaseCount(self::CONVERSIONS, 1);
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'poin_saat_konversi' => 10,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
    }

    public function test_tc17_sap_point_rule_weight_change_in_db_triggers_conversion(): void
    {
        AturanKonversiPoin::factory()->nonHseReward(10, self::BIKE)->create();
        HazardReport::withoutEvents(fn () => HazardReport::factory()->open()->count(3)->create([
            'reporter_id' => $this->nonHseEmployee->id,
        ]));

        // BEFORE: 3 laporan x bobot DB 1 = 3 pts (< 10) -> belum konversi.
        $this->calculationService->calculateForUser($this->nonHseEmployee);
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 3, false));
        $this->assertDatabaseCount(self::CONVERSIONS, 0);

        // UBAH BOBOT DI TABEL sap_point_rules: hazard_verified 1 -> 4 poin per laporan.
        SapPointRule::where('activity', SapCalculationService::ACTIVITY_HAZARD)->update(['points' => 4]);

        // AFTER: 3 laporan x bobot DB 4 = 12 pts (>= 10) -> reward Sepeda otomatis terbit.
        $this->calculationService->calculateForUser($this->nonHseEmployee);
        $this->assertDatabaseHas('history_sap', $this->expectedMonthlySummary('2026-12-01', 12, true));
        $this->assertDatabaseHas(self::CONVERSIONS, [
            'poin_saat_konversi' => 12,
            'ambang_saat_konversi' => 10,
            'keterangan' => self::BIKE,
        ]);
    }

    private function createRekapSap(User $user, Department $department, int $totalPoints): SapMonthlySummary
    {
        return SapMonthlySummary::create([
            'user_id' => $user->id,
            'period' => now()->startOfMonth()->format('Y-m-01'),
            'department_id' => $department->id,
            'is_hse_snapshot' => (bool) $department->is_hse,
            ...Pbi24DuskSeeder::activityCounts($totalPoints, (bool) $department->is_hse),
            'total_points' => $totalPoints,
            'target_met' => null,
            'reward_eligible' => false,
            'calculated_at' => now(),
        ]);
    }
}
