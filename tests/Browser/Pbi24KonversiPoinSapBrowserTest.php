<?php

namespace Tests\Browser;

use App\Models\AturanKonversiPoin;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\KonversiPoinSap;
use App\Models\Reward;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Database\Seeders\Pbi24DuskSeeder;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\PrintsSapTestAudit;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class Pbi24KonversiPoinSapBrowserTest extends DuskTestCase
{
    use PrintsSapTestAudit, UsesXamppTestTables;

    /** @var list<string> */
    private const AUDIT_TABLES = ['aturan_konversi_poin', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];

    private const RESULTS = '#sapConversionTable';

    private const EMPTY = '#sapConversionsEmpty';

    private const TOP = '#top3NonHseTable';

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
        $this->createIsolatedXamppTables();
        $this->seed(DemoSeeder::class);
        $this->employee = User::where('username', 'karyawan')->sole();
        $this->hse = User::where('username', 'hse')->sole();
        $this->admin = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $this->period = now(IdFormat::TZ)->startOfMonth()->toDateString();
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

    /**
     * Menyiapkan aktivitas baseline periode berjalan (sebelum aktivitas penentu diinput lewat form asli PBI terkait).
     */
    private function seedBaseline(User $user, int $hazards, int $inspections = 0, int $talks = 0, int $resolutions = 0): void
    {
        $date = Carbon::parse($this->period, IdFormat::TZ)->startOfMonth()->addHours(10)->utc();
        $fixtures = new Pbi23SapSeeder;

        Model::withoutEvents(function () use ($user, $date, $fixtures, $hazards, $inspections, $talks, $resolutions): void {
            $createdHazards = $hazards > 0
                ? HazardReport::factory()->open()->count($hazards)
                    ->sequence(fn (Sequence $sequence): array => [
                        'title' => 'Pemeriksaan jalur evakuasi blok '.($sequence->index + 1),
                        'location' => 'Area produksi blok '.($sequence->index + 1),
                    ])->create([
                        'reporter_id' => $user->id,
                        'reported_at' => $date,
                        'verified_at' => $date,
                        'description' => 'Material menutup akses ke jalur evakuasi.',
                        'immediate_action' => 'Pasang rambu dan pindahkan material.',
                    ])
                : collect();

            for ($i = 0; $i < $inspections; $i++) {
                $fixtures->inspection($user, $date->copy()->addDays($i)->toDateString());
            }

            for ($i = 0; $i < $talks; $i++) {
                $held = $date->copy()->addDays($i);
                SafetyTalk::factory()->byUser($user)->verified($this->admin)->create([
                    'topic' => 'Keselamatan di area produksi '.($i + 1),
                    'held_at' => $held,
                    'verified_at' => $held,
                    'published_at' => $held,
                ]);
            }

            foreach ($createdHazards->take($resolutions) as $report) {
                $fixtures->submission($report, $user, $date->toDateTimeString())->update([
                    'status' => HazardResolution::STATUS_ACCEPTED,
                    'reviewed_by' => $this->admin->id,
                    'reviewed_at' => $date,
                ]);
                $report->update(['status' => HazardReport::STATUS_CLOSED, 'closed_at' => $date]);
            }
        });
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
        }, 20)->waitFor('.alert-box.success')->assertSeeIn('.alert-box.success', 'Rekap pencapaian SAP berhasil diperbarui')->pause($this->demoMilliseconds(5));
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

    private function submitAndVerifyTalk(Browser $browser, User $employee, string $topic): SafetyTalk
    {
        $talk = $this->submitAndVerifySafetyTalkViaPbi20And21($browser, $employee, $this->admin, $topic);
        $this->currentUsername = $this->admin->username;

        return $talk;
    }

    public function test_tc01_non_hse_exact_threshold(): void
    {
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $auditTables = ['rewards', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login & input aturan Sepeda (10 pts) via form #ST-26 (PBI-22).
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);

            // 2. BEFORE: Baru 9 poin (6H+2I+1R) -> belum mencapai ambang.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '9')->assertSeeIn(self::TOP, self::BELOW)->assertPresent(self::EMPTY);
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // 3. Logout -> Karyawan Demo login via /login & kirim laporan ke-7 (PBI-11) -> Logout -> Admin verifikasi (PBI-14).
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-01');

            // 4. AFTER: 10 pts tepat di ambang Sepeda (10/10).
            $this->calculate($browser)->assertSeeIn(self::TOP, self::BIKE)->pause($this->demoMilliseconds(5))
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', '10 pts')
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(4)', '10 pts')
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
        $this->seedBaseline($this->employee, hazards: 10, inspections: 2, talks: 0, resolutions: 1);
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
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', '14 pts')
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(4)', '10 pts')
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
        $this->seedBaseline($this->hse, hazards: 6, inspections: 3, talks: 0, resolutions: 0);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login via /login & input Target HSE (10 pts) via form #ST-26 (PBI-22).
            $this->addHseTargetViaPbi22Form($browser, 10);

            // 2. BEFORE: Petugas HSE baru 9 pts (6H+3I) -> belum terpenuhi.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '9')->assertSeeIn('#statTargetMet', '0 HSE')->assertPresent(self::EMPTY);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 3. Logout -> Petugas HSE login via /login & catat Safety Talk (PBI-20) -> Logout -> Admin verifikasi (PBI-21).
            $this->submitAndVerifyTalk($browser, $this->hse, 'Safety Talk K3 Mingguan TC-03');

            // 4. AFTER: Target bulanan terpenuhi tanpa reward.
            $this->calculate($browser)->pause($this->demoMilliseconds(5))->assertSeeIn(self::RESULTS, self::TARGET)
                ->assertSeeIn(self::RESULTS, $this->hse->name)
                ->assertSeeIn(self::RESULTS, '10 pts')->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5))->screenshot('TC-03');
        });

        $summary = $this->summary($this->hse);
        $this->assertTrue($summary->target_met);
        $this->assertFalse($summary->reward_eligible);
        $this->assertSame([6, 3, 1, 0], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->printSapAuditComparison('ST-28 TC-03 (Login Visual + Form #ST-26 + PBI-20/21 Safety Talk: 9 pts -> 10 pts Terpenuhi)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc04_both_rewards_are_recorded_without_spending_points(): void
    {
        $this->seedBaseline($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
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
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '30')->pause($this->demoMilliseconds(5))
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
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login via /login & input Sepeda (10) via form #ST-26 + Karyawan kirim laporan ke-7 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-05');

            // 2. Refresh #1 -> BEFORE snapshot.
            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE);
            $before = KonversiPoinSap::sole()->getAttributes();
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 3. Refresh #2 -> AFTER: baris konversi identik (idempoten).
            $this->recalculate($browser)->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-05');
            $this->assertSame($before, KonversiPoinSap::sole()->getAttributes());
        });

        $this->printSapAuditComparison('ST-28 TC-05 (Login Visual + Form #ST-26 + PBI-11/14 lalu Hitung Ulang 2x: tetap 1 baris identik)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc06_corrected_total_revokes_the_only_reward(): void
    {
        $this->seedBaseline($this->employee, hazards: 11);
        $auditTables = ['aturan_konversi_poin', 'hazard_reports', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login & input Sepeda (10) via #ST-26 + Karyawan kirim laporan ke-12 via PBI-11/14 -> 12 pts & Sepeda terbit.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $twelfthReport = $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-12 untuk diarsipkan TC-06');

            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::TOTAL, '12');
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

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
            }

            // 3. AFTER: Total turun 8 pts -> Sepeda tercabut.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '8')
                ->assertSeeIn(self::TOP, self::BELOW)->assertPresent(self::EMPTY)
                ->assertSeeIn(self::EMPTY, 'Belum ada hasil konversi poin SAP pada periode ini')
                ->screenshot('TC-06');
        });

        $this->assertFalse($this->summary($this->employee)->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-06 (Login Visual + PBI-11/14 lalu Hapus via Modal PBI-16: 12 pts -> 8 pts cabut Sepeda)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    public function test_tc07_below_threshold(): void
    {
        $this->seedBaseline($this->employee, hazards: 8);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-9 TC-07');

            $this->calculate($browser)->assertSeeIn(self::TOTAL, '9')
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->assertSeeIn(self::TOP, self::BELOW)->assertSeeIn(self::TOP, '9 pts');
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
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login via /login & tunjukkan langsung halaman #ST-26 kosong ("Belum ada aturan tersimpan.").
            $this->openConversionRulesPage($browser)
                ->waitForTextIn('@reward-list-status', 'Belum ada aturan tersimpan.')
                ->waitForTextIn('@target-hse-list-status', 'Belum ada aturan tersimpan.');
            $browser->screenshot('TC-08-tanpa-aturan');
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Karyawan Demo login & kirim laporan ke-7 (PBI-11) -> Logout -> Admin verifikasi (PBI-14).
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-08');

            // 3. AFTER: 10 pts tersimpan aman, 0 HSE & 0 Reward.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)->assertSeeIn(self::TOP, '10 pts');
            $this->center($browser, self::TOP)->pause($this->demoMilliseconds(5))->screenshot('TC-08');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-08 (Login Visual + #ST-26 kosong + PBI-11/14 10 pts: 0 konversi tanpa error)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc09_inactive_rule(): void
    {
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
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
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-09');

            // 3. AFTER: Aturan nonaktif diabaikan -> 0 Reward.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->scrollIntoView('#statTargetMet')->pause($this->demoMilliseconds(5))->screenshot('TC-09');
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
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & hanya input Target HSE (10) via form #ST-26.
            $this->addHseTargetViaPbi22Form($browser, 10);
            $browser->screenshot('TC-10-hanya-target-hse');
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Karyawan Non-HSE login & capai 10 pts via form PBI-11/14.
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya ke-7 TC-10');

            // 3. AFTER: Non-HSE tidak menerima aturan HSE -> 0 konversi.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS)
                ->assertSeeIn(self::TOP, $this->employee->name)->assertSeeIn(self::TOP, '10 pts');

            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn('[data-stat-card="sap"]', '10')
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
        $this->seedBaseline($this->hse, hazards: 6, inspections: 3, talks: 0, resolutions: 0);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & hanya input Reward Sepeda (10) via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Logout -> Petugas HSE login & catat Safety Talk (PBI-20) -> Logout -> Admin verifikasi (PBI-21).
            $this->submitAndVerifyTalk($browser, $this->hse, 'Safety Talk K3 TC-11');

            // 3. AFTER: HSE tidak menerima reward Non-HSE -> 0 konversi.
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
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
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use ($prefix, &$beforeAudit): void {
            // 1. Admin login & input aturan Sepeda ambang 1 poin via form #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 1);

            // 2. Aktifkan simulasi gangguan penyimpanan konversi, lalu Karyawan kirim 1 laporan via PBI-11/14.
            DB::unprepared("CREATE TRIGGER {$prefix}fail_conversion BEFORE INSERT ON {$prefix}konversi_poin_sap
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ST28 TC-12'");
            try {
                $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya uji retry TC-12');
                $this->calculate($browser)->assertSeeIn(self::TOTAL, '1')
                    ->assertPresent(self::EMPTY)->screenshot('TC-12')->pause($this->demoMilliseconds(4));

                $summary = $this->summary($this->employee);
                $this->assertSame(1, $summary->total_points);
                $this->assertFalse($summary->reward_eligible);
                $this->assertDatabaseCount('konversi_poin_sap', 0);
                $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);
            } finally {
                DB::unprepared("DROP TRIGGER {$prefix}fail_conversion");
            }

            // 3. AFTER (retry): gangguan pulih -> Hitung Ulang -> Sepeda terbit.
            $this->recalculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-12-retry');
            $this->assertTrue($this->summary($this->employee)->reward_eligible);
        });

        $this->printSapAuditComparison('ST-28 TC-12 (Login Visual + Gagal simpan konversi -> poin 1 utuh -> retry terbit Sepeda)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc13a_non_hse_conversion_rewards_display_on_sap_and_employee_dashboard(): void
    {
        $this->seedBaseline($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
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
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5));
            $this->personalDashboard($browser, $this->employee)->pause($this->demoMilliseconds(5))->assertSee('Hak Reward K3')
                ->assertSeeIn(self::PERSONAL_REWARDS, 'Sepeda (10 pts)')
                ->assertSeeIn(self::PERSONAL_REWARDS, self::VOUCHER.' (25 pts)')
                ->assertSee('Menuju: Jaket K3')->assertSee('30 / 50 poin')->assertDontSee('🎁');
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-13a');
        });

        $this->printSapAuditComparison('ST-28 TC-13a (Login Visual + 3 Reward #ST-26 + PBI-11/14 30 pts: Sinkron Admin & Dashboard)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc13b_hse_conversion_target_displays_on_sap_and_hse_dashboard(): void
    {
        $this->seedBaseline($this->hse, hazards: 11);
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
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(5));
            $this->personalDashboard($browser, $this->hse)->pause($this->demoMilliseconds(5))
                ->assertSeeIn(self::PERSONAL_TARGET, 'Target K3 (HSE)')
                ->assertSeeIn(self::PERSONAL_TARGET, self::TARGET)
                ->assertSee('Ambang 10 pts (tercapai pada 12 pts)')->assertDontSee('🎁')
                ->assertSee('12 / 15 (80%)');
            $this->center($browser, self::PERSONAL_TARGET)->screenshot('TC-13b');
        });

        $this->printSapAuditComparison('ST-28 TC-13b (Login Visual + Target HSE #ST-26 + PBI-11/14 12 pts: Sinkron Admin & Dashboard HSE 80%)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc13c_revoked_conversion_updates_ui_when_points_drop_below_threshold(): void
    {
        $this->seedBaseline($this->employee, hazards: 19, inspections: 5, talks: 2, resolutions: 3);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Admin login & input Sepeda (10) & Voucher Belanja (25) via #ST-26 + Karyawan kirim laporan ke-20 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, self::VOUCHER, 25);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya penentu TC-13c');

            $this->calculate($browser)->assertCount(self::RESULTS.' tbody tr', 2);
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 2. Koreksi poin: void 18 entri hazard -> turun 30 -> 12 pts (Voucher tercabut, Sepeda tetap).
            $this->employee->sapEntries()->where('period', $this->period)
                ->where('activity', SapCalculationService::ACTIVITY_HAZARD)->orderBy('id')->limit(18)
                ->update(['is_void' => true, 'void_reason' => 'Koreksi poin TC-13c']);
            $this->recalculate($browser)->assertSeeIn(self::TOTAL, '12')
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertDontSeeIn(self::RESULTS, self::VOUCHER)
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', '30 pts')
                ->scrollIntoView(self::RESULTS)->screenshot('TC-13c');
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, self::BIKE)
                ->assertDontSeeIn(self::PERSONAL_REWARDS, self::VOUCHER);
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-13c-pribadi');
        });

        $this->assertTrue($this->summary($this->employee)->reward_eligible);
        $this->printSapAuditComparison('ST-28 TC-13c (Login Visual + Koreksi 30 -> 12 pts: hanya Sepeda tersisa di Admin & Dashboard)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    public function test_tc14_guest_redirected_and_employee_isolated_to_own_conversion(): void
    {
        $other = User::factory()->create(['name' => 'Karyawan Lain', 'department_id' => $this->employee->department_id]);
        $this->seedBaseline($this->employee, hazards: 6, inspections: 2, talks: 0, resolutions: 1);
        $this->seedBaseline($other, hazards: 25);
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit): void {
            // 1. Tamu diarahkan ke /login saat membuka /sap atau /dashboard.
            $browser->visitRoute('sap.index')->waitForLocation('/login')->pause($this->demoMilliseconds(4))
                ->visitRoute('dashboard')->waitForLocation('/login')->pause($this->demoMilliseconds(4));

            // 2. Admin login via /login & input Sepeda (10) & Motor Mini (25) via #ST-26 + Karyawan A kirim laporan ke-7 via PBI-11/14.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);
            $this->addRewardViaPbi22Form($browser, 'Motor Mini', 25);
            $this->submitAndVerifyHazardViaPbi11And14($browser, $this->employee, 'Laporan bahaya Karyawan A TC-14');

            // 3. Admin menghitung ulang -> melihat Sepeda (A) & Motor Mini (B).
            $this->calculate($browser)->assertSeeIn(self::RESULTS, 'Karyawan Lain')
                ->assertSeeIn(self::RESULTS, 'Motor Mini');
            $before = KonversiPoinSap::orderBy('id')->get()->toArray();
            $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, $this->period);

            // 4. Logout Admin -> Karyawan A login via /login -> hanya lihat Sepeda di /dashboard & ditolak 403 di /sap.
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, self::BIKE)
                ->assertDontSeeIn(self::PERSONAL_REWARDS, 'Motor Mini')->assertDontSee('Karyawan Lain')
                ->assertDontSee(self::TARGET)->screenshot('TC-14-pribadi')->pause($this->demoMilliseconds(5))
                ->visitRoute('sap.index')->waitForText('403')->assertDontSee('Pencapaian SAP Karyawan')
                ->assertMissing(self::RESULTS)->screenshot('TC-14');
            $this->assertSame($before, KonversiPoinSap::orderBy('id')->get()->toArray());
        });

        $this->printSapAuditComparison('ST-28 TC-14 (Login Visual + Isolasi Akses Tamu & Karyawan A vs B)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, $this->period));
    }

    /**
     * ST-28 TC-15: Integrasi form #ST-26 (PBI-22) + Perubahan Angka Ambang Reward Non-HSE (hanya aktor Admin).
     * Alur: Admin login 1x via /login -> 0 aturan -> Tambah Sepeda 10 (terbit)
     * -> Ubah ambang 10 -> 15 (tercabut) -> Ubah ambang 15 -> 12 (terbit lagi).
     */
    public function test_tc15_pbi22_form_threshold_changes_grant_and_revoke_conversion(): void
    {
        $this->seedBaseline($this->employee, hazards: 12);
        $auditTables = ['rewards', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // BEFORE: Admin login 1x via /login -> 12 poin tanpa aturan konversi di #ST-26 -> 0 Reward.
            $this->calculate($browser)
                ->assertSeeIn(self::TOTAL, '12')
                ->assertSeeIn('#statTargetMet', '0 Reward')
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
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', '12 pts')
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(4)', '10 pts')
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-15-terbit-10');

            // PERUBAHAN ANGKA NAIK VIA FORM #ST-26: Ubah ambang Sepeda 10 -> 15 (> 12 pts).
            $this->updateRewardThresholdViaPbi22Form($browser, $reward, 15);
            $this->calculate($browser)
                ->assertSeeIn(self::TOP, self::BELOW)
                ->assertSeeIn('#statTargetMet', '0 Reward')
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
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', '12 pts')
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(4)', '12 pts')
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
        $this->seedBaseline($this->employee, hazards: 9);
        $auditTables = ['aturan_konversi_poin', 'hazard_reports', 'history_sap', 'konversi_poin_sap', 'sap_log_perhitungan'];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login & input aturan Sepeda (10 pts) lewat form asli #ST-26.
            $this->addRewardViaPbi22Form($browser, self::BIKE, 10);

            // 2. BEFORE: Karyawan Demo baru 9 poin (< 10) -> belum mencapai ambang.
            $this->calculate($browser)
                ->assertSeeIn(self::TOTAL, '9')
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

            // 4. Logout -> Admin login via /login & verifikasi laporan menjadi Open (PBI-14).
            $this->ensureLoggedInAs($browser, $this->admin);
            $this->verifyHazardViaPbi14Form($browser, $report);

            // 5. AFTER: Buka /sap TANPA klik Hitung Ulang -> poin otomatis 10 & Sepeda otomatis terbit!
            $browser->visitRoute('sap.index', [
                'year' => (int) substr($this->period, 0, 4),
                'month' => (int) substr($this->period, 5, 2),
            ])->waitFor(self::RESULTS)
                ->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn(self::TOP, self::BIKE)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->assertSeeIn(self::RESULTS, self::BIKE)
                ->scrollIntoView(self::RESULTS)
                ->pause($this->demoMilliseconds(5))
                ->screenshot('TC-16-after-sap');

            // 6. Logout Admin -> Karyawan Demo login via /login & cek Dashboard -> Sepeda (10 pts) langsung tampil.
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, 'Sepeda (10 pts)')
                ->pause($this->demoMilliseconds(4));
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-16');
        });

        $summary = $this->summary($this->employee);
        $this->assertSame(10, $summary->total_points);
        $this->assertTrue($summary->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 1);
        $this->printSapAuditComparison('ST-28 TC-16 (Login Visual + E2E PBI-11 -> PBI-14 -> PBI-23 -> PBI-24: 9 pts -> 10 pts + Sepeda)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
    }

    /**
     * ST-28 TC-17: Karyawan HSE isi Inspeksi Harian (PBI-17) -> Admin review (PBI-25) -> Perubahan Angka Target HSE via #ST-26 (10 -> 20).
     */
    public function test_tc17_pbi22_hse_target_threshold_change_grants_and_revokes_target(): void
    {
        $this->seedBaseline($this->hse, hazards: 6, inspections: 2, talks: 1, resolutions: 0);
        $auditTables = ['daily_inspection', ...self::AUDIT_TABLES];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Petugas HSE login via /login & kirim Inspeksi Harian ke-3 (PBI-17, status submitted, 10 poin).
            $this->ensureLoggedInAs($browser, $this->hse);
            $inspection = $this->submitDailyInspectionViaPbi17Form($browser);
            $this->assertSame('submitted', $inspection->status);
            $this->assertSame(10, $this->summary($this->hse)->total_points);
            $this->assertDatabaseCount('konversi_poin_sap', 0);

            $this->ensureLoggedInAs($browser, $this->admin);
            $reviewed = $this->reviewDailyInspectionViaPbi25Modal($browser, $inspection);
            $this->assertSame('closed', $reviewed->status);

            // 3. BEFORE: Petugas HSE punya 10 pts (6H+3I+1ST), belum ada aturan Target HSE di #ST-26.
            $this->calculate($browser)
                ->assertSeeIn(self::TOTAL, '10')
                ->assertSeeIn('#statTargetMet', '0 HSE')
                ->assertPresent(self::EMPTY)
                ->pause($this->demoMilliseconds(4));
            $beforeAudit = $this->captureSapAuditState($auditTables, $this->period);

            // 4. INPUT VIA FORM #ST-26: Tambah Target HSE ambang 10 poin -> Target terpenuhi (1 HSE).
            $target = $this->addHseTargetViaPbi22Form($browser, 10);
            $this->calculate($browser)
                ->assertSeeIn('#statTargetMet', '1 HSE')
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
                ->assertSeeIn('#statTargetMet', '0 HSE')
                ->assertPresent(self::EMPTY)
                ->scrollIntoView(self::EMPTY)
                ->pause($this->demoMilliseconds(4))
                ->screenshot('TC-17');
        });

        $summary = $this->summary($this->hse);
        $this->assertSame(10, $summary->total_points);
        $this->assertFalse($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
        $this->printSapAuditComparison('ST-28 TC-17 (Login Visual + PBI-17 HSE -> PBI-25 Review -> #ST-26 Target 10 Terpenuhi -> Naik 20 Tercabut)', $beforeAudit, $this->captureSapAuditState($auditTables, $this->period));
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
