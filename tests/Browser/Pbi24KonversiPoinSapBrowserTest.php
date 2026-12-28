<?php

namespace Tests\Browser;

use App\Models\AturanKonversiPoin;
use App\Models\HazardReport;
use App\Models\KonversiPoinSap;
use App\Models\Reward;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Database\Seeders\Pbi24DuskSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\PrintsSapTestAudit;
use Tests\Concerns\SubmitsSapActivities;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class Pbi24KonversiPoinSapBrowserTest extends DuskTestCase
{
    use PrintsSapTestAudit, SubmitsSapActivities, UsesXamppTestTables;

    /** @var list<string> */
    private const AUDIT_TABLES = ['aturan_konversi_poin', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];

    private const RESULTS = '#sapConversionTable';

    private const EMPTY = '#sapConversionsEmpty';

    private const TOP = '#top3NonHseTable';

    private const TOP_POINTS = self::TOP.' .badge-points';

    private const CONVERSION_COUNTS = '#statTargetMet';

    private const NO_CONVERSIONS = '0 HSE • 0 Reward';

    private const CONVERTED_POINTS = self::RESULTS.' tbody td:nth-child(3)';

    private const CONVERSION_THRESHOLD = self::RESULTS.' tbody td:nth-child(4)';

    private const REFRESH = '#btnRecalculateSap';

    private const BIKE = 'Sepeda';

    private const VOUCHER = Pbi24DuskSeeder::VOUCHER;

    private const TARGET = 'Target bulanan terpenuhi';

    private const BELOW = 'Belum Mencapai Ambang';

    private const PERSONAL_REWARDS = '[data-sap-conversions]';

    private const PERSONAL_TARGET = '[data-sap-hse-conversion]';

    private const TOTAL = '#statTotalPoints';

    private User $admin;

    private User $employee;

    private User $hse;

    private string $period;

    private ?string $currentUsername = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Pbi23SapSeeder::DUSK_TIME_UTC);
        $this->createIsolatedXamppTables();
        $this->seed(DemoSeeder::class);
        $this->employee = User::where('username', 'karyawan')->sole();
        $this->hse = User::where('username', 'hse')->sole();
        $this->admin = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $this->period = now(IdFormat::TZ)->startOfMonth()->toDateString();
        $this->assertSame(Pbi23SapSeeder::MONTH, $this->period);
        $this->currentUsername = null;
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupSapAuditArtifacts();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Memastikan sesi aktif sesuai aktor target secara visual melalui tombol Logout dan halaman /login.
     * Jika aktor yang sama masih login, sesi langsung dilanjutkan tanpa logout berulang.
     */
    private function ensureLoggedInAs(Browser $browser, User $user): Browser
    {
        if ($this->currentUsername === $user->username) {
            return $browser;
        }

        $this->loginViaForm($browser, $user->username);
        $this->currentUsername = $user->username;

        return $browser;
    }

    private function center(Browser $browser, string $selector): Browser
    {
        $browser->script("document.querySelector('{$selector}').scrollIntoView({block: 'center', behavior: 'instant'})");

        return $browser;
    }

    private function summary(User $user): SapMonthlySummary
    {
        return SapMonthlySummary::where('user_id', $user->id)->where('period', $this->period)->sole();
    }

    private function calculate(Browser $browser): Browser
    {
        $this->ensureLoggedInAs($browser, $this->admin)
            ->visitRoute('sap.index', [
                'year' => (int) substr($this->period, 0, 4),
                'month' => (int) substr($this->period, 5, 2),
            ])->waitFor(self::REFRESH);

        return $this->recalculate($browser);
    }

    private function recalculate(Browser $browser): Browser
    {
        $this->center($browser, self::REFRESH)->pause($this->demoMilliseconds(5));

        return $browser->waitForReload(function (Browser $page): void {
            $this->confirmSapRefresh($page, self::REFRESH);
        }, 20)->waitFor('.alert-box.success')->tap($this->fitSapTablesForScreenshot(...))->assertSeeIn('.alert-box.success', 'Rekap pencapaian SAP berhasil diperbarui')->pause($this->demoMilliseconds(5));
    }

    private function personalDashboard(Browser $browser, User $employee): Browser
    {
        return $this->ensureLoggedInAs($browser, $employee)
            ->visitRoute('dashboard')->waitFor('[data-stat-card="sap"]')
            ->assertDontSee('Khusus admin')->assertDontSee('Aturan Konversi Poin dan Reward')
            ->assertMissing('#dashboardSidebar a[href="'.route('sap.index').'"]')
            ->assertPresent('#dashboardSidebar a[href="'.route('sap.mine').'"]');
    }

    private function addRewardViaPbi22Form(Browser $browser, string $name = self::BIKE, int $threshold = 10): Reward
    {
        $this->openConversionRulesPage($browser)
            ->click('@reward-add')->waitFor('@rule-editor')
            ->type('@rule-name', $name)->type('@rule-threshold', (string) $threshold)
            ->pause($this->demoMilliseconds(3))
            ->click('@rule-save')
            ->waitForTextIn('@aturan-konversi-success', 'Reward Non-HSE berhasil ditambahkan.')
            ->waitForTextIn('@reward-table', $name)
            ->waitForTextIn('@reward-table', $threshold.' poin')
            ->pause($this->demoMilliseconds(3));

        return Reward::query()->where('name', $name)->where('required_points', $threshold)->latest('id')->firstOrFail();
    }

    private function addHseTargetViaPbi22Form(Browser $browser, int $threshold = 10): AturanKonversiPoin
    {
        $this->openConversionRulesPage($browser)
            ->click('@target-hse-add')->waitFor('@rule-editor')
            ->type('@rule-threshold', (string) $threshold)
            ->pause($this->demoMilliseconds(3))
            ->click('@rule-save')
            ->waitForTextIn('@aturan-konversi-success', 'Target HSE berhasil ditambahkan.')
            ->waitForTextIn('@target-hse-table', $threshold.' poin')
            ->pause($this->demoMilliseconds(3));

        return AturanKonversiPoin::kategori(AturanKonversiPoin::KATEGORI_HSE)
            ->where('ambang_poin', $threshold)->latest('id')->firstOrFail();
    }

    private function submitAndVerifyHazardViaPbi11And14(Browser $browser, User $reporter, string $title): HazardReport
    {
        $this->ensureLoggedInAs($browser, $reporter);
        $report = $this->submitHazardViaPbi11Form($browser, $title);
        $this->ensureLoggedInAs($browser, $this->admin);
        $this->verifyHazardViaPbi14Form($browser, $report);

        return $report->fresh();
    }

    private function submitAndVerifyTalk(Browser $browser, User $employee, string $topic, ?\Closure $onPending = null): SafetyTalk
    {
        $talk = $this->submitAndVerifySafetyTalkViaPbi20And21($browser, $employee, $this->admin, $topic, $onPending);
        $this->currentUsername = $this->admin->username;

        return $talk;
    }

    public function test_tc01_non_hse_exact_threshold(): void
    {
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $auditTables = ['rewards', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login & input aturan Sepeda (10 pts) via form #ST-26 (PBI-22).
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);

            // 2. BEFORE: Baru 9 poin (6H+2I+1R) -> belum mencapai ambang.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '9'))->assertSeeIn(self::TOP, self::BELOW)->assertPresent(self::EMPTY);
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // 3. Logout -> Karyawan Demo login via /login & kirim laporan ke-7 (PBI-11) -> Logout -> Admin verifikasi (PBI-14).
            $this->ensureLoggedInAs($browser, $this->employee);
            $report = $this->submitHazardViaPbi11Form($browser, 'Laporan bahaya penentu TC-01');
            $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
            $this->assertSame(9, $this->summary($this->employee)->total_points);
            $this->assertFalse($this->summary($this->employee)->reward_eligible);
            $this->assertDatabaseCount('konversi_poin_sap', 0);
            $browser->visitRoute('hazards.show', $report)->waitForText('Menunggu Verifikasi')
                ->screenshot('TC-01-pending');
            $this->ensureLoggedInAs($browser, $this->admin);
            $this->verifyHazardViaPbi14Form($browser, $report);

            // 4. AFTER: 10 pts tepat di ambang Sepeda (10/10).
            $this->calculate($browser)->assertSeeIn(self::TOP, self::BIKE)->pause($this->demoMilliseconds(5))
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '10 pts'))
                ->tap($this->exactSapValue(self::CONVERSION_THRESHOLD, '10 pts'))
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-01');
        });

        $summary = $this->summary($this->employee);
        $this->assertTrue($summary->reward_eligible);
        $this->assertSame(10, $summary->total_points);
        $this->assertSame([7, 2, 0, 1], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->assertSame(10, $summary->conversions()->sole()->poin_saat_konversi);
        $this->printSapAuditComparison('ST-28 TC-01 (Login Visual + Form #ST-26 + PBI-11/14: 9 pts -> 10 pts Sepeda)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    public function test_tc02_non_hse_above_threshold(): void
    {
        $this->submitActivities($this->employee, hazards: 10, inspections: 2, talks: 0, resolutions: 1);
        $auditTables = ['rewards', 'daily_inspection', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login & input aturan Sepeda (10 pts) via form #ST-26 (PBI-22).
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);

            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);
            $this->ensureLoggedInAs($browser, $this->employee);
            $inspection = $this->submitDailyInspectionViaPbi17Form($browser);
            $this->assertSame('submitted', $inspection->status);
            $summary = $this->summary($this->employee);
            $this->assertSame(14, $summary->total_points);
            $conversion = $summary->conversions()->sole();
            $this->assertSame(14, $conversion->poin_saat_konversi);

            $this->ensureLoggedInAs($browser, $this->admin);
            $reviewed = $this->reviewDailyInspectionViaPbi25Modal($browser, $inspection);
            $this->assertSame('closed', $reviewed->status);

            $this->assertSame($conversion->id, $summary->conversions()->sole()->id);
            $this->calculate($browser)->assertSeeIn(self::TOP, self::BIKE)->pause($this->demoMilliseconds(5))
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '14 pts'))
                ->tap($this->exactSapValue(self::CONVERSION_THRESHOLD, '10 pts'))
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-02');
        });

        $summary = $this->summary($this->employee);
        $this->assertTrue($summary->reward_eligible);
        $this->assertSame(14, $summary->total_points);
        $this->assertSame([10, 3, 0, 1], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->assertSame(14, $summary->conversions()->sole()->poin_saat_konversi);
        $this->printSapAuditComparison('ST-28 TC-02 (Login Visual + PBI-17 Karyawan -> PBI-25 Review Admin: 14 pts -> Sepeda 1x)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    public function test_tc03_exact_hse_target(): void
    {
        $this->prepareHseActivityTargets($this->hse, $this->period);
        $this->submitActivities($this->hse, hazards: 6, inspections: 3, talks: 0, resolutions: 0);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login via /login & input Target HSE (10 pts) via form #ST-26 (PBI-22).
            $this->addHseTargetViaPbi22Form($browser, 10);

            // 2. BEFORE: Petugas HSE baru 9 pts (6H+3I) -> belum terpenuhi.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '9'))->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))->assertPresent(self::EMPTY);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 3. Logout -> Petugas HSE login via /login & catat Safety Talk (PBI-20) -> Logout -> Admin verifikasi (PBI-21).
            $this->fitSapTablesForScreenshot($browser);
            $this->center($browser, '#hseAchievementTable')->assertMissing('#sapTargetsEmpty')
                ->tap($this->exactSapValue('#hseAchievementTable .badge-points', '9 pts'))
                ->tap($this->exactSapValue('#hseAchievementTable tbody td:nth-child(6) strong', '83,33%'))->assertSeeIn('#hseAchievementTable', 'Target Belum Terpenuhi')
                ->screenshot('TC-03-01-admin');
            $this->personalDashboard($browser, $this->hse)->waitFor('[data-hse-targets]');
            $this->center($browser, '[data-hse-targets]')->tap($this->exactSapValue('[data-hse-targets] > div:nth-child(1) strong', '6 / 4 (100%)'))
                ->tap($this->exactSapValue('[data-hse-targets] > div:nth-child(2) strong', '3 / 3 (100%)'))->tap($this->exactSapValue('[data-hse-targets] > div:nth-child(3) strong', '0 / 1 (0%)'))
                ->pause($this->demoMilliseconds(5))->screenshot('TC-03-02-ringkasan');
            $browser->visitRoute('sap.mine')->waitFor('section.stats')->assertMissing('#employeeSapEmpty')
                ->tap($this->exactSapValue('section.stats > div:last-child strong', '83,33%'))->tap($this->exactSapValue('section.stats > div:nth-child(3) strong', '0 / 1'))
                ->pause($this->demoMilliseconds(5))->screenshot('TC-03-03-pencapaian');
            $this->submitAndVerifyTalk($browser, $this->hse, self::TALK_TOPIC, function (SafetyTalk $talk) use ($browser): void {
                $this->assertNull($talk->verified_at);
                $this->assertSame(9, $this->summary($this->hse)->total_points);
                $this->assertDatabaseCount('konversi_poin_sap', 0);
                $browser->screenshot('TC-03-04-menunggu');
            });

            // 4. AFTER: Target bulanan terpenuhi tanpa reward.
            $this->assertSame(10, $this->summary($this->hse)->total_points);
            $browser->visitRoute('sap.index')->waitFor(self::RESULTS)->tap($this->fitSapTablesForScreenshot(...))->tap($this->exactSapValue('#hseAchievementTable tbody [data-col="safety_talk"] strong', '1 / 1'))
                ->assertSeeIn(self::RESULTS, self::TARGET)
                ->assertSeeIn(self::RESULTS, $this->hse->name)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '10 pts'))->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-03');
            $this->personalDashboard($browser, $this->hse)->waitFor('[data-hse-targets]');
            $this->center($browser, '[data-hse-targets]')->tap($this->exactSapValue('[data-hse-targets] > div:nth-child(3) strong', '1 / 1 (100%)'))
                ->assertSeeIn(self::PERSONAL_TARGET, self::TARGET)->screenshot('TC-03-05-terpenuhi');
            $browser->visitRoute('sap.mine')->waitFor('section.stats')->tap($this->exactSapValue('section.stats > div:nth-child(3) strong', '1 / 1'))
                ->tap($this->exactSapValue('section.stats > div:last-child strong', '100,00%'))->assertSeeIn('section.stats', self::TARGET)
                ->screenshot('TC-03-06-pencapaian');
        });

        $summary = $this->summary($this->hse);
        $this->assertTrue($summary->target_met);
        $this->assertFalse($summary->reward_eligible);
        $this->assertSame([6, 3, 1, 0], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->printSapAuditComparison('ST-28 TC-03 (Login Visual + Form #ST-26 + PBI-20/21 Safety Talk: 9 pts -> 10 pts Terpenuhi)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc04_both_rewards_are_recorded_without_spending_points(): void
    {
        $this->submitActivities($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
        $auditTables = ['rewards', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login & input 2 aturan reward (Sepeda 10 & Voucher Belanja 25) via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, self::VOUCHER, 25);
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // 2. Logout -> Karyawan Demo login & kirim laporan ke-20 (PBI-11) -> Logout -> Admin verifikasi (PBI-14) -> 30 pts.
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-04');

            // 3. AFTER: Kedua reward terbit terpisah dan total poin tetap 30 (tidak dipotong).
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '30'))->pause($this->demoMilliseconds(5))
                ->assertCount(self::RESULTS.' tbody tr', 2)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::RESULTS, self::VOUCHER)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-04');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(30, $summary->total_points);
        $this->assertSame([20, 5, 2, 3], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->assertSame([10, 25], $summary->conversions->pluck('ambang_saat_konversi')->all());
        $this->printSapAuditComparison('ST-28 TC-04 (Login Visual + Form #ST-26 2 Reward + PBI-11/14: 30 pts utuh -> Sepeda & Voucher)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    public function test_tc05_two_refreshes_do_not_duplicate_a_conversion(): void
    {
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $this->assertSame(9, $this->summary($this->employee)->total_points);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$checkpoints): void {
            // 1. Admin login via /login & input Sepeda (10) via form #ST-26 + Karyawan kirim laporan ke-7 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-05');

            // 2. Simpan hasil hitung ulang pertama.
            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE);
            $before = KonversiPoinSap::sole()->getAttributes();
            $checkpoints['Setelah hitung ulang pertama'] = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 3. Refresh #2 -> AFTER: baris konversi identik (idempoten).
            $this->recalculate($browser)->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-05');
            $this->assertSame($before, KonversiPoinSap::sole()->getAttributes());
        });

        $this->printSapAuditComparison('ST-28 TC-05 (Login Visual + Form #ST-26 + PBI-11/14 lalu Hitung Ulang 2x: tetap 1 baris identik)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period), $checkpoints);
    }

    public function test_tc06_corrected_total_revokes_the_only_reward(): void
    {
        $this->submitActivities($this->employee, hazards: 11);
        $auditTables = ['aturan_konversi_poin', 'hazard_reports', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];
        $this->assertSame(11, $this->summary($this->employee)->total_points);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$checkpoints, $auditTables): void {
            // 1. Admin login & input Sepeda (10) via #ST-26 + Karyawan kirim laporan ke-12 via PBI-11/14 -> 12 pts & Sepeda terbit.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $twelfthReport = $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-12 untuk diarsipkan TC-06');

            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->tap($this->exactSapValue(self::TOTAL, '12'));
            $checkpoints['Sebelum empat laporan diarsipkan'] = $this->captureSapAuditState($auditTables, $this->period);

            $this->center($browser, self::RESULTS)->screenshot('TC-06-sebelum-arsip');
            $reports = HazardReport::where('reporter_id', $this->employee->id)
                ->where('id', '!=', $twelfthReport->id)
                ->orderBy('id')->limit(3)->get()->push($twelfthReport);
            $this->assertCount(4, $reports);
            foreach ($reports as $index => $report) {
                $this->deleteHazardViaPbi16Modal($browser, $report, 'Laporan ganda dengan laporan sebelumnya');
                $this->assertSoftDeleted($report);
                $this->assertDatabaseHas('audit_logs', [
                    'action' => 'arsip',
                    'entity_type' => 'hazard_report',
                    'entity_id' => $report->id,
                    'actor_id' => $this->admin->id,
                ]);
                $this->assertDatabaseHas('pencapaian', [
                    'activity' => SapCalculationService::ACTIVITY_HAZARD,
                    'source_id' => $report->id,
                    'user_id' => $this->employee->id,
                    'is_void' => true,
                ]);
                $summary = $this->summary($this->employee);
                $this->assertSame(11 - $index, $summary->total_points);
                $this->assertSame($index < 2, $summary->reward_eligible);
                if ($index < 3) {
                    $points = $summary->total_points;
                    $browser->visitRoute('sap.index', ['month' => 12, 'year' => 2026])
                        ->waitFor(self::TOP)->tap($this->fitSapTablesForScreenshot(...))
                        ->tap($this->exactSapValue(self::TOP_POINTS, $points.' pts'));
                    if ($points >= 10) {
                        $browser->assertSeeIn(self::TOP, self::BIKE)->assertCount(self::RESULTS.' tbody tr', 1);
                    } else {
                        $browser->assertDontSeeIn(self::TOP, self::BIKE)->assertPresent(self::EMPTY);
                    }
                    $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-06-'.$points.'pts');
                    $checkpoints['Setelah arsip, '.$points.' poin'] = $this->captureSapAuditState($auditTables, $this->period);
                }
            }

            // 3. AFTER: Total turun 8 pts -> Sepeda tercabut.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '8'))
                ->assertSeeIn(self::TOP, self::BELOW)->assertPresent(self::EMPTY)
                ->assertSeeIn(self::EMPTY, 'Belum ada hasil konversi poin SAP pada periode ini')
                ->screenshot('TC-06');
        });

        $this->assertFalse($this->summary($this->employee)->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-06 (Login Visual + PBI-11/14 lalu Hapus via Modal PBI-16: 12 pts -> 8 pts cabut Sepeda)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period), $checkpoints);
    }

    private function serverLogPath(): string
    {
        return base_path(getenv('DUSK_ARTIFACTS').'/http.log');
    }

    private function serverLogOffset(): int
    {
        $path = $this->serverLogPath();
        $this->assertFileExists($path);
        clearstatcache(true, $path);

        return filesize($path);
    }

    private function assertRuleLog(int $offset, User $user, ?string $missingCategory): void
    {
        $summary = $this->summary($user);
        $lines = explode("\n", file_get_contents($this->serverLogPath(), offset: $offset));
        $events = collect($lines)->map(fn (string $line): mixed => json_decode($line, true))
            ->where('context.reason', 'no_active_rule')
            ->where('context.user_id', $user->id);

        if ($missingCategory === null) {
            $this->assertCount(0, $events);

            return;
        }

        $event = $events->sole();
        $this->assertSame('ERROR', $event['level_name']);
        $this->assertStringContainsString('UC-26', $event['message']);
        $this->assertSame($missingCategory, $event['context']['kategori']);
        $this->assertSame($summary->id, $event['context']['rekap_sap_id']);
        $this->assertSame($this->period, $event['context']['period']);
        $this->assertSame(10, $event['context']['total_points']);
    }

    private function assertRewardStatus(Browser $browser, string $message): void
    {
        $browser->assertSeeIn('@sap-reward-status-'.$this->employee->id, $message)
            ->assertDontSeeIn(self::TOP, self::BELOW);
    }

    public function test_tc07_below_threshold(): void
    {
        $this->submitActivities($this->employee, hazards: 8);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
            $offset = $this->serverLogOffset();
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-9 TC-07');
            $this->assertRuleLog($offset, $this->employee, null);

            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '9'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->assertSeeIn(self::TOP, self::BELOW)->tap($this->exactSapValue(self::TOP_POINTS, '9 pts'));
            $browser->tap($this->exactSapValue('@sap-reward-status-'.$this->employee->id, self::BELOW.' · Kurang 1 poin'));
            $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-07');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(9, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-07 (Login Visual + Form #ST-26 ambang 10 + PBI-11/14 9 pts: Belum Mencapai Ambang)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc08_without_rules(): void
    {
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login via /login & tunjukkan langsung halaman #ST-26 kosong ("Belum ada aturan tersimpan.").
            $this->openConversionRulesPage($browser)
                ->waitForTextIn('@reward-list-status', 'Belum ada aturan tersimpan.')
                ->waitForTextIn('@target-hse-list-status', 'Belum ada aturan tersimpan.');
            $browser->screenshot('TC-08-tanpa-aturan');
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Karyawan Demo login & kirim laporan ke-7 (PBI-11) -> Logout -> Admin verifikasi (PBI-14).
            $offset = $this->serverLogOffset();
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-08');
            $this->assertRuleLog($offset, $this->employee, AturanKonversiPoin::KATEGORI_NON_HSE);

            $refreshOffset = $this->serverLogOffset();
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '10'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)->tap($this->exactSapValue(self::TOP_POINTS, '10 pts'));
            $this->assertRuleLog($refreshOffset, $this->employee, AturanKonversiPoin::KATEGORI_NON_HSE);
            $this->assertRewardStatus($browser, 'Belum ada aturan aktif');
            $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-08');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-08 (Login Visual + #ST-26 kosong + PBI-11/14 10 pts: 0 konversi, kegagalan UC-26 tercatat)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc09_inactive_rule(): void
    {
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & input Sepeda (10) via form #ST-26, lalu nonaktifkan & tampilkan badge Nonaktif.
            $reward = $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $reward->update(['is_active' => false]);
            $reward->aturanKonversi()->update(['aktif' => false]);
            $this->openConversionRulesPage($browser)->waitForTextIn('@reward-row-'.$reward->id, 'Nonaktif');
            $browser->screenshot('TC-09-sepeda-nonaktif');
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Karyawan Demo login & kirim laporan ke-7 (PBI-11) -> Logout -> Admin verifikasi (PBI-14).
            $offset = $this->serverLogOffset();
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-09');
            $this->assertRuleLog($offset, $this->employee, AturanKonversiPoin::KATEGORI_NON_HSE);

            // 3. AFTER: Aturan nonaktif diabaikan -> 0 Reward.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '10'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS);
            $this->assertRewardStatus($browser, 'Reward Non-HSE nonaktif');
            $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-09');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-09 (Login Visual + Aturan Nonaktif #ST-26 + PBI-11/14 10 pts: 0 konversi)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc10_non_hse_cannot_earn_hse_target(): void
    {
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & hanya input Target HSE (10) via form #ST-26.
            $this->addHseTargetViaPbi22Form($browser, 10);
            $browser->screenshot('TC-10-hanya-target-hse');
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Karyawan Non-HSE login & capai 10 pts via form PBI-11/14.
            $offset = $this->serverLogOffset();
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-10');
            $this->assertRuleLog($offset, $this->employee, AturanKonversiPoin::KATEGORI_NON_HSE);

            // 3. AFTER: Non-HSE tidak menerima aturan HSE -> 0 konversi.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '10'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->assertSeeIn(self::TOP, $this->employee->name)->tap($this->exactSapValue(self::TOP_POINTS, '10 pts'));
            $this->assertRewardStatus($browser, 'Belum ada aturan Non-HSE');
            $this->center($browser, self::TOP)->screenshot('TC-10-non-hse');

            $this->personalDashboard($browser, $this->employee)
                ->tap($this->exactSapValue('[data-stat-card="sap"] .card-stat-val', '10'))
                ->assertMissing(self::PERSONAL_TARGET)->assertMissing(self::PERSONAL_REWARDS)
                ->pause($this->demoMilliseconds(5))->screenshot('TC-10');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-10 (Login Visual + #ST-26 hanya Target HSE + Non-HSE 10 pts: 0 konversi)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc11_hse_cannot_earn_reward(): void
    {
        $this->submitActivities($this->hse, hazards: 6, inspections: 3, talks: 0, resolutions: 0);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & hanya input Reward Sepeda (10) via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Petugas HSE login & catat Safety Talk (PBI-20) -> Logout -> Admin verifikasi (PBI-21).
            $offset = $this->serverLogOffset();
            $this->submitAndVerifyTalk($browser, $this->hse, 'Safety Talk K3 TC-11');
            $this->assertRuleLog($offset, $this->hse, AturanKonversiPoin::KATEGORI_HSE);

            // 3. AFTER: HSE tidak menerima reward Non-HSE -> 0 konversi.
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '10'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->scrollIntoView(self::EMPTY)->pause($this->demoMilliseconds(5))->screenshot('TC-11');
        });

        $summary = $this->summary($this->hse);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-11 (Login Visual + #ST-26 hanya Sepeda Non-HSE + HSE 10 pts: 0 konversi)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc12_conversion_failure_keeps_the_point_and_allows_retry(): void
    {
        $prefix = DB::connection()->getTablePrefix();
        $this->assertSame(0, (int) $this->employee->sapEntries()->where('period', $this->period)->where('is_void', false)->sum('points'));
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use ($prefix, &$checkpoints): void {
            // 1. Admin login & input aturan Sepeda ambang 1 poin via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 1);

            // 2. Aktifkan simulasi gangguan penyimpanan konversi, lalu Karyawan kirim 1 laporan via PBI-11/14.
            DB::unprepared("CREATE TRIGGER {$prefix}fail_conversion BEFORE INSERT ON {$prefix}konversi_poin_sap
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ST28 TC-12'");
            try {
                $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya uji retry TC-12');
                $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '1'))
                    ->assertPresent(self::EMPTY)->assertSeeIn(self::TOP, 'Konversi belum tercatat')->screenshot('TC-12')->pause($this->demoMilliseconds(4));

                $summary = $this->summary($this->employee);
                $this->assertSame(1, $summary->total_points);
                $this->assertFalse($summary->reward_eligible);
                $this->assertDatabaseCount('konversi_poin_sap', 0);
                $checkpoints['Setelah penyimpanan konversi gagal'] = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
            } finally {
                DB::unprepared("DROP TRIGGER {$prefix}fail_conversion");
            }

            // 3. AFTER (retry): gangguan pulih -> Hitung Ulang -> Sepeda terbit.
            $this->recalculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-12-retry');
            $summary = $this->summary($this->employee);
            $this->assertTrue($summary->reward_eligible);
            $this->assertSame(1, $summary->total_points);
            $this->assertSame(self::BIKE, $summary->conversions()->sole()->keterangan);
        });

        $this->printSapAuditComparison('ST-28 TC-12 (Login Visual + Awal 0 poin -> gagal simpan konversi -> poin 1 utuh -> retry terbit Sepeda)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period), $checkpoints);
    }

    public function test_tc13a_non_hse_conversion_rewards_display_on_sap_and_employee_dashboard(): void
    {
        $this->submitActivities($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & input 3 aturan reward (Sepeda 10, Voucher Belanja 25, Jaket K3 50) via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, self::VOUCHER, 25);
            $this->addRewardViaPbi22Form($browser, 'Jaket K3', 50);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Karyawan Demo login & kirim laporan ke-20 (PBI-11) -> Logout -> Admin verifikasi (PBI-14) -> 30 pts.
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-13a');

            // 3. AFTER: Sinkron di /sap Admin dan /dashboard Karyawan (logout Admin -> login Karyawan Demo).
            $this->calculate($browser)->assertSeeIn(self::TOP, $this->employee->name)
                ->assertSeeIn(self::TOP, self::BIKE)->assertSeeIn(self::TOP, self::VOUCHER)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::RESULTS, self::VOUCHER)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-13a-admin');
            $this->personalDashboard($browser, $this->employee)->pause($this->demoMilliseconds(5))->assertSee('Hak Reward K3')
                ->tap($this->exactSapValue(self::PERSONAL_REWARDS.' span:first-child', 'Sepeda (10 pts)'))
                ->tap($this->exactSapValue(self::PERSONAL_REWARDS.' span:last-child', self::VOUCHER.' (25 pts)'))
                ->assertSee('Menuju: Jaket K3')->tap($this->exactSapValue(self::PERSONAL_REWARDS.' + .target-item-head strong', '30 / 50 poin'))->assertDontSee('🎁');
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-13a');
        });

        $this->printSapAuditComparison('ST-28 TC-13a (Login Visual + 3 Reward #ST-26 + PBI-11/14 30 pts: Sinkron Admin & Dashboard)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc13b_hse_conversion_target_displays_on_sap_and_hse_dashboard(): void
    {
        $this->submitActivities($this->hse, hazards: 11);
        SapTarget::create([
            'user_id' => $this->hse->id,
            'period' => $this->period,
            'activity' => SapCalculationService::ACTIVITY_HAZARD,
            'target_count' => 15,
            'created_by' => $this->admin->id,
        ]);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & input Target HSE (10) via form #ST-26.
            $this->addHseTargetViaPbi22Form($browser, 10);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Petugas HSE login & kirim laporan ke-12 (PBI-11) -> Logout -> Admin verifikasi (PBI-14) -> 12 pts.
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->hse, 'Laporan bahaya HSE ke-12 TC-13b');

            // 3. AFTER: Sinkron di /sap Admin dan /dashboard Petugas HSE (logout Admin -> login Petugas HSE).
            $this->calculate($browser)->assertSeeIn('#hseAchievementTable', $this->hse->name)
                ->assertSeeIn('#hseAchievementTable', self::TARGET)
                ->assertSeeIn(self::RESULTS, $this->hse->name)->assertSeeIn(self::RESULTS, self::TARGET)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-13b-admin');
            $this->personalDashboard($browser, $this->hse)->pause($this->demoMilliseconds(5))
                ->assertSeeIn(self::PERSONAL_TARGET, 'Target K3 (HSE)')
                ->assertSeeIn(self::PERSONAL_TARGET, self::TARGET)
                ->tap($this->exactSapValue(self::PERSONAL_TARGET.' > div:last-child', 'Ambang 10 pts (tercapai pada 12 pts)'))->assertDontSee('🎁')
                ->tap($this->exactSapValue('[data-hse-targets] strong', '12 / 15 (80%)'));
            $this->center($browser, self::PERSONAL_TARGET)->screenshot('TC-13b');
        });

        $this->printSapAuditComparison('ST-28 TC-13b (Login Visual + Target HSE #ST-26 + PBI-11/14 12 pts: Sinkron Admin & Dashboard HSE 80%)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc13c_revoked_conversion_updates_ui_when_points_drop_below_threshold(): void
    {
        $this->submitActivities($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
        $this->assertSame(29, $this->summary($this->employee)->total_points);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$checkpoints): void {
            // 1. Admin login & input Sepeda (10) & Voucher Belanja (25) via #ST-26 + Karyawan kirim laporan ke-20 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, self::VOUCHER, 25);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-13c');

            $this->calculate($browser)->assertCount(self::RESULTS.' tbody tr', 2);
            $checkpoints['Setelah laporan ke-20, sebelum arsip'] = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            $reports = HazardReport::where('reporter_id', $this->employee->id)->latest('id')->limit(18)->get();
            $this->assertCount(18, $reports);
            foreach ($reports as $index => $report) {
                $this->deleteHazardViaPbi16Modal($browser, $report, 'Laporan ganda dengan laporan sebelumnya');
                $this->assertSoftDeleted($report);
                $this->assertDatabaseHas('pencapaian', [
                    'user_id' => $this->employee->id, 'activity' => SapCalculationService::ACTIVITY_HAZARD,
                    'source_id' => $report->id, 'is_void' => true,
                ]);
                $summary = $this->summary($this->employee);
                $this->assertSame(29 - $index, $summary->total_points);
                $this->assertSame($index < 5 ? 2 : 1, $summary->conversions()->count());
                if (in_array($summary->total_points, [25, 24], true)) {
                    $this->captureVoucherThreshold($browser, $summary);
                    $checkpoints['Setelah '.($index + 1).' laporan diarsipkan'] = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
                }
            }
            $this->assertSame(2, $summary->hazard_count);
            $this->calculate($browser)->tap($this->exactSapValue(self::TOTAL, '12'))
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertDontSeeIn(self::RESULTS, self::VOUCHER)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '30 pts'))
                ->scrollIntoView(self::RESULTS)->screenshot('TC-13c');
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, self::BIKE)
                ->assertDontSeeIn(self::PERSONAL_REWARDS, self::VOUCHER);
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-13c-pribadi');
        });

        $this->assertTrue($this->summary($this->employee)->reward_eligible);
        $this->printSapAuditComparison('ST-28 TC-13c (Login Visual + Koreksi 30 -> 12 pts: hanya Sepeda tersisa di Admin & Dashboard)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period), $checkpoints);
    }

    private function captureVoucherThreshold(Browser $browser, SapMonthlySummary $summary): void
    {
        $points = $summary->total_points;
        $rewards = $points === 25 ? [self::BIKE, self::VOUCHER] : [self::BIKE];
        $this->assertSame($rewards, $summary->conversions->pluck('keterangan')->all());
        $browser->visitRoute('sap.index', ['month' => 12, 'year' => 2026])
            ->waitFor(self::TOP)->tap($this->fitSapTablesForScreenshot(...))
            ->tap($this->exactSapValue(self::TOP_POINTS, $points.' pts'))
            ->assertSeeIn(self::TOP, self::BIKE)
            ->assertCount(self::RESULTS.' tbody tr', count($rewards));
        if ($points === 25) {
            $browser->assertSeeIn(self::TOP, self::VOUCHER);
        } else {
            $browser->assertDontSeeIn(self::TOP, self::VOUCHER);
        }
        $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-13c-'.$points.'pts');
    }

    public function test_tc14_guest_redirected_and_employee_isolated_to_own_conversion(): void
    {
        $other = (new Pbi23SapSeeder)->employee('dusk_karyawan_b', 'Karyawan Lain');
        $this->submitActivities($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $this->submitActivities($other, hazards: 25);
        $this->assertSame(9, $this->summary($this->employee)->total_points);
        $this->assertSame(25, $this->summary($other)->total_points);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$checkpoints, $other): void {
            // 1. Tamu diarahkan ke /login saat membuka /sap atau /dashboard.
            $browser->visitRoute('sap.index')->waitForLocation('/login')->pause($this->demoMilliseconds(4))
                ->visitRoute('dashboard')->waitForLocation('/login')->pause($this->demoMilliseconds(4));

            // 2. Admin login via /login & input Sepeda (10) & Motor Mini (25) via #ST-26 + Karyawan A kirim laporan ke-7 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, 'Motor Mini', 25);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya Karyawan A TC-14');

            // 3. Admin menghitung ulang -> melihat Sepeda (A) & Motor Mini (B).
            $this->calculate($browser)->assertCount(self::RESULTS.' tbody tr', 3)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->assertSeeIn(self::RESULTS, $other->name)
                ->assertSeeIn(self::RESULTS, 'Motor Mini');
            $this->assertSame([self::BIKE], $this->summary($this->employee)->conversions->pluck('keterangan')->all());
            $this->assertSame([self::BIKE, 'Motor Mini'], $this->summary($other)->conversions->pluck('keterangan')->all());
            $this->center($browser, self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-14-admin');
            $before = KonversiPoinSap::orderBy('id')->get()->toArray();
            $checkpoints['Setelah verifikasi dan hitung ulang, sebelum uji akses'] = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 4. Logout Admin -> Karyawan A login via /login -> hanya lihat Sepeda di /dashboard & ditolak 403 di /sap.
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, self::BIKE)
                ->assertDontSeeIn(self::PERSONAL_REWARDS, 'Motor Mini')->assertDontSee('Karyawan Lain')
                ->assertDontSee(self::TARGET)->screenshot('TC-14-pribadi')->pause($this->demoMilliseconds(5))
                ->visitRoute('sap.index')->waitForText('403')->assertDontSee('Pencapaian SAP Karyawan')
                ->assertMissing(self::RESULTS)->screenshot('TC-14');
            $this->assertSame($before, KonversiPoinSap::orderBy('id')->get()->toArray());
        });

        $this->printSapAuditComparison('ST-28 TC-14 (Login Visual + Isolasi Akses Tamu & Karyawan A vs B)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period), $checkpoints);
    }

    /**
     * ST-28 TC-15: Integrasi form #ST-26 (PBI-22) + Perubahan Angka Ambang Reward Non-HSE (hanya aktor Admin).
     * Alur: Admin login 1x via /login -> 0 aturan -> Tambah Sepeda 10 (terbit)
     * -> Ubah ambang 10 -> 15 (tercabut) -> Ubah ambang 15 -> 12 (terbit lagi).
     */
    public function test_tc15_pbi22_form_threshold_changes_grant_and_revoke_conversion(): void
    {
        $this->submitActivities($this->employee, hazards: 12);
        $auditTables = ['rewards', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // BEFORE: Admin login 1x via /login -> 12 poin tanpa aturan konversi di #ST-26 -> 0 Reward.
            $this->calculate($browser)
                ->tap($this->exactSapValue(self::TOTAL, '12'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)
                ->pause($this->demoMilliseconds(4));
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // INPUT VIA FORM #ST-26 (PBI-22): Tambah Reward Sepeda ambang 10 poin.
            $this->openConversionRulesFromSap($browser)
                ->click('@reward-add')->waitFor('@rule-editor')
                ->type('@rule-name', self::BIKE)->type('@rule-threshold', '10')
                ->pause($this->demoMilliseconds(4))
                ->click('@rule-save')
                ->waitForTextIn('@aturan-konversi-success', 'Reward Non-HSE berhasil ditambahkan.')
                ->waitForTextIn('@reward-table', '10 poin')
                ->pause($this->demoMilliseconds(4));

            $reward = Reward::query()->where('name', self::BIKE)->sole();
            $this->assertSame(10, $reward->aturanKonversi()->sole()->ambang_poin);

            // AFTER 1: Kembali ke /sap & Hitung Ulang -> Sepeda terbit (12 pts vs ambang 10 pts).
            $this->calculate($browser)
                ->assertSeeIn(self::TOP, self::BIKE)
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '12 pts'))
                ->tap($this->exactSapValue(self::CONVERSION_THRESHOLD, '10 pts'))
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-15-terbit-10');

            // PERUBAHAN ANGKA NAIK VIA FORM #ST-26: Ubah ambang Sepeda 10 -> 15 (> 12 pts).
            $this->updateRewardThresholdViaPbi22Form($browser, $reward, 15);
            $this->calculate($browser)
                ->assertSeeIn(self::TOP, self::BELOW)
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)
                ->scrollIntoView(self::EMPTY)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-15-tercabut-15');
            $this->assertDatabaseCount('konversi_poin_sap', 0);

            // PERUBAHAN ANGKA TURUN VIA FORM #ST-26: Ubah ambang Sepeda 15 -> 12 (== 12 pts).
            $this->updateRewardThresholdViaPbi22Form($browser, $reward, 12);
            $this->calculate($browser)
                ->assertSeeIn(self::TOP, self::BIKE)
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->tap($this->exactSapValue(self::CONVERTED_POINTS, '12 pts'))
                ->tap($this->exactSapValue(self::CONVERSION_THRESHOLD, '12 pts'))
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-15');
        });

        $summary = $this->summary($this->employee);
        $this->assertTrue($summary->reward_eligible);
        $this->assertSame(12, $summary->conversions()->sole()->ambang_saat_konversi);
        $this->printSapAuditComparison('ST-28 TC-15 (Login Visual Admin + Form #ST-26: Tambah 10 -> Naik 15 Tercabut -> Turun 12 Terbit)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    /**
     * ST-28 TC-16: Integrasi End-to-End PBI-11 (Buat Laporan) -> PBI-14 (Verifikasi) -> PBI-23 -> PBI-24.
     * Membuktikan asal poin dan pengaruh nyata sebelum vs sesudah penambahan laporan terverifikasi.
     */
    public function test_tc16_pbi11_form_and_pbi14_verification_cross_threshold_automatically(): void
    {
        $this->submitActivities($this->employee, hazards: 9);
        $auditTables = ['aturan_konversi_poin', 'hazard_reports', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];
        $beforeAudit = [];
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, &$checkpoints, $auditTables): void {
            // 1. Admin login via /login & input aturan Sepeda (10 pts) lewat form asli #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);

            // 2. BEFORE: Karyawan Demo baru 9 poin (< 10) -> belum mencapai ambang.
            $this->calculate($browser)
                ->tap($this->exactSapValue(self::TOTAL, '9'))
                ->assertSeeIn(self::TOP, self::BELOW)
                ->assertPresent(self::EMPTY)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-16-before-9pts');
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // 3. Logout -> Karyawan Demo login via /login & kirim laporan ke-10 (PBI-11, status pending_verification).
            $this->ensureLoggedInAs($browser, $this->employee);
            $report = $this->submitHazardViaPbi11Form($browser, 'Tumpahan oli jalur forklift TC-16');

            // Cek tengah: belum diverifikasi HSE -> poin MASIH 9 dan konversi MASIH 0.
            $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
            $this->assertSame(9, $this->summary($this->employee)->total_points);
            $this->assertDatabaseCount('konversi_poin_sap', 0);
            $checkpoints['Menunggu verifikasi laporan ke-10'] = $this->captureSapAuditState($auditTables, $this->period);
            $browser->visitRoute('hazards.show', $report)
                ->waitForText('Menunggu Verifikasi')->assertSee($report->title)
                ->pause($this->demoMilliseconds(5))->screenshot('TC-16-pending');

            // 4. Logout -> Admin login via /login & verifikasi laporan menjadi Open (PBI-14).
            $this->ensureLoggedInAs($browser, $this->admin);
            $this->verifyHazardViaPbi14Form($browser, $report);

            // 5. AFTER: Buka /sap TANPA klik Hitung Ulang -> poin otomatis 10 & Sepeda otomatis terbit!
            $browser->visitRoute('sap.index', [
                'year' => (int) substr($this->period, 0, 4),
                'month' => (int) substr($this->period, 5, 2),
            ])->waitFor(self::RESULTS)->tap($this->fitSapTablesForScreenshot(...))
                ->tap($this->exactSapValue(self::TOTAL, '10'))
                ->assertSeeIn(self::TOP, self::BIKE)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->assertSeeIn(self::RESULTS, self::BIKE)
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(5))
                ->screenshot('TC-16-after-sap');

            // 6. Logout Admin -> Karyawan Demo login via /login & cek Dashboard -> Sepeda (10 pts) langsung tampil.
            $this->personalDashboard($browser, $this->employee)
                ->tap($this->exactSapValue(self::PERSONAL_REWARDS.' span:first-child', 'Sepeda (10 pts)'))
                ->pause($this->demoMilliseconds(4));
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-16');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertTrue($summary->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->printSapAuditComparison('ST-28 TC-16 (Login Visual + E2E PBI-11 -> PBI-14 -> PBI-23 -> PBI-24: 9 pts -> 10 pts + Sepeda)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period), $checkpoints);
    }

    /**
     * ST-28 TC-17: Karyawan HSE isi Inspeksi Harian (PBI-17) -> Admin review (PBI-25) -> Perubahan Angka Target HSE via #ST-26 (10 -> 20).
     */
    public function test_tc17_pbi22_hse_target_threshold_change_grants_and_revokes_target(): void
    {
        $this->submitActivities($this->hse, hazards: 6, inspections: 2, talks: 1, resolutions: 0);
        $auditTables = ['daily_inspection', ...self::AUDIT_TABLES];
        $this->assertSame(9, $this->summary($this->hse)->total_points);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);
        $checkpoints = [];

        $this->browse(function (Browser $browser) use (&$checkpoints, $auditTables): void {
            // 1. Petugas HSE login via /login & kirim Inspeksi Harian ke-3 (PBI-17, status submitted, 10 poin).
            $this->ensureLoggedInAs($browser, $this->hse);
            $inspection = $this->submitDailyInspectionViaPbi17Form($browser);
            $this->assertSame('submitted', $inspection->status);
            $this->assertSame(10, $this->summary($this->hse)->total_points);
            $this->assertDatabaseCount('konversi_poin_sap', 0);

            $this->ensureLoggedInAs($browser, $this->admin);
            $reviewed = $this->reviewDailyInspectionViaPbi25Modal($browser, $inspection);
            $this->assertSame('closed', $reviewed->status);

            // 3. Setelah inspeksi: Petugas HSE punya 10 pts (6H+3I+1ST), belum ada aturan Target HSE di #ST-26.
            $this->calculate($browser)
                ->tap($this->exactSapValue(self::TOTAL, '10'))
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)
                ->pause($this->demoMilliseconds(4));
            $checkpoints['Setelah inspeksi, sebelum menetapkan target'] = $this->captureSapAuditState($auditTables, $this->period);

            // 4. INPUT VIA FORM #ST-26: Tambah Target HSE ambang 10 poin -> Target terpenuhi (1 HSE).
            $target = $this->addHseTargetViaPbi22Form($browser, 10);
            $this->calculate($browser)
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, '1 HSE • 0 Reward'))
                ->assertSeeIn(self::RESULTS, self::TARGET)
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-17-terpenuhi-10');

            // 5. PERUBAHAN ANGKA NAIK VIA FORM #ST-26: Ubah Target HSE 10 -> 20 (> 10 pts) -> Target tercabut.
            $this->assertSame(10, $target->ambang_poin);
            $this->assertDatabaseHas('konversi_poin_sap', [
                'rekap_sap_id' => $this->summary($this->hse)->id,
                'aturan_konversi_id' => $target->id,
                'poin_saat_konversi' => 10,
                'ambang_saat_konversi' => 10,
            ]);
            $checkpoints['Target 10 poin terpenuhi'] = $this->captureSapAuditState($auditTables, $this->period);
            $row = '@target-hse-row-'.$target->id;
            $this->openConversionRulesPage($browser)
                ->waitFor($row)->click($row.' @target-hse-edit')
                ->waitFor('@rule-editor')
                ->clear('@rule-threshold')->type('@rule-threshold', '20')
                ->pause($this->demoMilliseconds(4))
                ->click('@rule-save')
                ->waitForTextIn($row, '20 poin');
            $this->assertSame(20, $target->refresh()->ambang_poin);

            $this->calculate($browser)
                ->tap($this->exactSapValue(self::CONVERSION_COUNTS, self::NO_CONVERSIONS))
                ->assertPresent(self::EMPTY)
                ->scrollIntoView(self::EMPTY)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-17');
        });

        $summary = $this->summary($this->hse);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-17 (Login Visual + PBI-17 HSE -> PBI-25 Review -> #ST-26 Target 10 Terpenuhi -> Naik 20 Tercabut)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period), $checkpoints);
    }

    private function openConversionRulesFromSap(Browser $browser): Browser
    {
        return $browser->waitFor('@aturan-konversi-menu')
            ->click('@aturan-konversi-menu')
            ->waitFor('@aturan-konversi-page')
            ->waitUntilEnabled('@reward-add')
            ->waitUntilEnabled('@target-hse-add')
            ->pause($this->demoMilliseconds(3));
    }

    private function openConversionRulesPage(Browser $browser): Browser
    {
        return $this->ensureLoggedInAs($browser, $this->admin)
            ->visitRoute('sap.aturan-konversi.index')
            ->waitFor('@aturan-konversi-page')
            ->waitUntilEnabled('@reward-add')
            ->waitUntilEnabled('@target-hse-add')
            ->pause($this->demoMilliseconds(3));
    }

    private function updateRewardThresholdViaPbi22Form(Browser $browser, Reward $reward, int $newThreshold): void
    {
        $row = '@reward-row-'.$reward->id;
        $this->openConversionRulesPage($browser)
            ->waitFor($row)->click($row.' @reward-edit')
            ->waitFor('@rule-editor')
            ->clear('@rule-threshold')->type('@rule-threshold', (string) $newThreshold)
            ->pause($this->demoMilliseconds(3))
            ->click('@rule-save')
            ->waitForTextIn($row, $newThreshold.' poin')
            ->pause($this->demoMilliseconds(3));
    }
}
