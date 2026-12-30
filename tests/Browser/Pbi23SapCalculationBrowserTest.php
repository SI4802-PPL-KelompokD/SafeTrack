<?php

namespace Tests\Browser;

use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardReport;
use App\Models\SapEntry;
use App\Models\User;
use App\Services\SapActivityCollector;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Database\Seeders\Pbi21Pbi22SafetyTalkSeeder;
use Database\Seeders\Pbi23SapSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Laravel\Dusk\Browser;
use RuntimeException;
use Tests\Concerns\BuildsSapFixtures;
use Tests\Concerns\PrintsSapTestAudit;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class Pbi23SapCalculationBrowserTest extends DuskTestCase
{
    use BuildsSapFixtures, PrintsSapTestAudit, UsesXamppTestTables;

    /** @var list<string> */
    private const AUDIT_TABLES = ['sap_point_rules', 'hazard_reports', 'pencapaian', 'history_sap', 'sap_log_perhitungan'];

    private const BUTTON = '#btnRecalculateSap';

    private const UPDATED = '#lastUpdatedLabel';

    private const TOTAL = '#statTotalPoints';

    private const TOP = '#top3NonHseTable';

    private const TOP_POINTS = self::TOP.' .badge-points';

    private const PERSONAL_POINTS = '#employeeSapPoints';

    private const PARTICIPATING = '#statParticipating';

    private const EMPTY_TOP = 'Belum ada kontribusi Non-HSE pada periode ini';

    private const PERIOD = ['month' => 12, 'year' => 2026];

    private ?string $currentUsername = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Pbi23SapSeeder::DUSK_TIME_UTC);
        $this->createIsolatedXamppTables();
        $this->prepareEmployees();
        $this->currentUsername = null;
        $this->assertEmptySapLedger();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupSapAuditArtifacts();
        } finally {
            parent::tearDown();
        }
    }

    private function ensureLoggedInAs(Browser $browser, User $user): Browser
    {
        if ($this->currentUsername === $user->username) {
            return $browser;
        }

        $this->loginViaForm($browser, $user->username);
        $this->currentUsername = $user->username;

        return $browser;
    }

    private function scrollTo(Browser $browser, string $selector): Browser
    {
        $this->fitSapTablesForScreenshot($browser);
        $behavior = $this->demoMilliseconds(1) > 0 ? 'smooth' : 'instant';
        $browser->script("document.querySelector('{$selector}')?.scrollIntoView({block: 'center', behavior: '{$behavior}'})");

        return $browser;
    }

    private function openSap(Browser $browser, int $month = 12): Browser
    {
        return $this->ensureLoggedInAs($browser, $this->admin)
            ->visitRoute('sap.index', ['year' => 2026, 'month' => $month])
            ->waitFor(self::BUTTON)->assertSelected('#selectMonth', (string) $month)
            ->assertSelected('#selectYear', '2026')->tap($this->fitSapTablesForScreenshot(...))->pause($this->demoMilliseconds(10));
    }

    private function refreshSap(Browser $browser, bool $success = true): Browser
    {
        $this->scrollTo($browser, self::BUTTON)->pause($this->demoMilliseconds(8));
        $browser->waitForReload(function (Browser $page): void {
            $this->confirmSapRefresh($page, self::BUTTON);
        }, 20);
        $alert = $success ? '.alert-box.success' : '.alert-box.error';

        return $browser->waitFor($alert)->assertSeeIn($alert, $success ? self::SUCCESS : self::FAILURE)
            ->assertEnabled(self::BUTTON)->tap($this->fitSapTablesForScreenshot(...))->pause($this->demoMilliseconds(14));
    }

    private function fourActivitiesViaChrome(Browser $browser): void
    {
        $this->earnPointsViaChrome($browser, $this->budi, 1, 1, 1, 1, $this->sari);
        $this->assertFourSources();
    }

    /** Biarkan transaksi dari form masuk ke antrean MySQL tanpa menjalankan worker terlebih dahulu. */
    private function queueBrowserActivity(\Closure $submit): void
    {
        $prefix = DB::connection()->getTablePrefix();
        $flag = storage_path('framework/testing/'.$prefix.'queue');
        File::ensureDirectoryExists(dirname($flag));
        File::put($flag, 'database');
        try {
            $submit();
        } finally {
            File::delete($flag);
        }
        $job = DB::table('jobs')->where('queue', $prefix.'sap')->sole();
        $this->assertSame(CalculateSapForUserJob::class, json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR)['displayName']);
        $this->recordSapStage('Transaksi tersimpan · perhitungan menunggu worker');
    }

    private function queueInspection(Browser $browser): void
    {
        $this->ensureLoggedInAs($browser, $this->budi);
        $this->queueBrowserActivity(function () use ($browser): void {
            $inspection = $this->submitDailyInspectionViaPbi17Form($browser, 9);
            $this->assertSame($this->budi->id, $inspection->inspector_id);
            $this->assertDatabaseMissing('pencapaian', ['source_id' => $inspection->id, 'activity' => SapCalculationService::ACTIVITY_INSPECTION]);
        });
    }

    public function test_hse_refresh_preserves_nine_points_and_activity_progress(): void
    {
        $this->browse(function (Browser $browser): void {
            $hse = User::where('username', 'hse')->sole();
            $this->prepareHseActivityTargets($hse, self::DECEMBER);
            $this->addHseTargetViaPbi22Form($browser, 10);
            $this->earnPointsViaChrome($browser, $hse, hazards: 6, inspections: 3);
            $row = '[data-hse-name="Petugas HSE"]';
            $this->openSap($browser)->tap($this->exactSapValue($row.' .badge-points', '9 pts'));
            $this->fitSapTablesForScreenshot($browser);
            $this->scrollTo($browser, $row)->pause($this->demoMilliseconds(12))->tap($this->sapEvidence('HSE-before'));
            $this->refreshSap($browser)->assertMissing('#sapTargetsEmpty')->assertMissing('#hseHistoryEmpty');
            $this->fitSapTablesForScreenshot($browser);
            $this->scrollTo($browser, $row)->pause($this->demoMilliseconds(12));
            $browser->tap($this->exactSapValue($row.' [data-col="hazard"] strong', '6 / 4'))
                ->tap($this->exactSapValue($row.' [data-col="inspection"] strong', '3 / 3'))
                ->tap($this->exactSapValue($row.' [data-col="safety_talk"] strong', '0 / 1'))
                ->tap($this->exactSapValue($row.' td:nth-child(6) strong', '83,33%'))
                ->tap($this->exactSapValue($row.' .badge-points', '9 pts'))
                ->assertSeeIn($row, 'Target Belum Terpenuhi');
            $browser->tap($this->sapEvidence('HSE-after-refresh'));
        });
    }

    public function test_tc01_admin_opens_december_and_searches_for_budi(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->fourActivitiesViaChrome($browser));
            $before = $this->snapshot();
            $browser->visit('/login')->waitFor('#login')->pause($this->demoMilliseconds(7))
                ->type('login', 'admin')->pause($this->demoMilliseconds(7))
                ->type('password', 'DemoOnly!2026')->pause($this->demoMilliseconds(7))
                ->press('Masuk ke workspace')->waitForLocation('/dashboard', 15)->pause($this->demoMilliseconds(8))
                ->visitRoute('sap.index', self::PERIOD)->waitFor(self::BUTTON)
                ->assertSelected('#selectMonth', '12')->assertSelected('#selectYear', '2026')
                ->assertSee('Pencapaian SAP Karyawan')->assertSeeIn('.page-tag', 'SAFETY ACHIEVEMENT POINTS')
                ->assertSee('Total Poin Terdistribusi')->assertSee('Karyawan Berpartisipasi')
                ->assertSee('Rata-rata Poin')->assertSee('Konversi Terpenuhi')
                ->assertSee('Top 3 Karyawan Non-HSE')->assertSee('Pencapaian HSE')
                ->tap($this->exactSapValue(self::TOTAL, '4'))->assertSeeIn(self::UPDATED, self::DISPLAY_TIME)
                ->assertSeeIn(self::BUTTON, 'Hitung Ulang SAP')->tap($this->sapEvidence('TC-01'))->pause($this->demoMilliseconds(16))
                ->type('#inputSearch', 'Budi')->pause($this->demoMilliseconds(10))->click('#btnFilterSubmit')
                ->waitForTextIn(self::TOP, $this->budi->name)->assertQueryStringHas('search', 'Budi');
            $this->scrollTo($browser, self::TOP)->tap($this->sapEvidence('TC-01-search'));
            $this->assertSame($before, $this->snapshot());
        });
    }

    public function test_tc02_admin_sees_one_activity_in_each_column(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $this->openSap($browser)->pause($this->demoMilliseconds(12));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(16))
                ->assertSeeIn(self::TOP, $this->budi->name);
            foreach ([4, 5, 6, 7] as $column) {
                $browser->tap($this->exactSapValue(self::TOP." tbody td:nth-child($column)", '1'));
            }
            $browser->tap($this->exactSapValue(self::TOP_POINTS, '4 pts'))->pause($this->demoMilliseconds(14))->tap($this->sapEvidence('TC-02'));
            $this->assertFourSources();
        });
    }

    public function test_tc03_andi_sees_zero_personal_points_after_refresh(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->refreshSap($this->openSap($browser))->tap($this->exactSapValue(self::PARTICIPATING, '0 / 8'))
                ->pause($this->demoMilliseconds(8));
            $this->ensureLoggedInAs($browser, $this->andi)->visitRoute('sap.mine', self::PERIOD)
                ->waitFor(self::PERSONAL_POINTS)->tap($this->exactSapValue(self::PERSONAL_POINTS, '0 poin'))->tap($this->sapEvidence('TC-03'));
        });
        $this->assertZero($this->andi);
    }

    public function test_tc04_new_report_updates_only_sari(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->fourActivitiesViaChrome($browser));
            $before = $this->summary($this->budi)->getAttributes();
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '4'))->assertDontSeeIn(self::TOP, $this->sari->name);
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(16));
            $this->ensureLoggedInAs($browser, $this->sari);
            $report = $this->submitHazardViaPbi11Form($browser, ...self::OIL_REPORT);
            $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
            $this->assertDatabaseMissing('history_sap', ['user_id' => $this->sari->id, 'period' => self::DECEMBER]);
            $this->assertDatabaseMissing('pencapaian', [
                'activity' => SapCalculationService::ACTIVITY_HAZARD,
                'source_id' => $report->id,
            ]);
            $browser->visitRoute('hazards.show', $report)->waitForText('Menunggu Verifikasi')->tap($this->sapEvidence('TC-04-pending'));
            $this->ensureLoggedInAs($browser, app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin());
            $this->verifyHazardViaPbi14Form($browser, $report);
            $this->openSap($browser)->waitForTextIn(self::TOP, $this->sari->name)->pause($this->demoMilliseconds(14))
                ->tap($this->exactSapValue(self::TOP.' tr[data-rank="2"] .badge-points', '1 pts'))
                ->tap($this->exactSapValue(self::TOTAL, '5'));
            $this->scrollTo($browser, self::TOP)->tap($this->sapEvidence('TC-04'));
            $this->assertSame($before, $this->summary($this->budi)->getAttributes());
            $this->assertSame(1, $this->summary($this->sari)->total_points);
        });
    }

    public function test_tc05_admin_refreshes_eight_employees(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->fourActivitiesViaChrome($browser));
            $this->openSap($browser)->assertSeeIn(self::UPDATED, self::DISPLAY_TIME);
            $this->refreshSap($browser)->tap($this->exactSapValue(self::PARTICIPATING, '1 / 8'))
                ->assertSeeIn(self::UPDATED, $this->summary($this->budi)->calculated_at->timezone(IdFormat::TZ)->format('d/m/Y H:i'))
                ->assertDontSeeIn(self::UPDATED, self::DISPLAY_TIME)->tap($this->sapEvidence('TC-05'));
            $this->assertManualLog();
        });
    }

    public function test_tc06_missed_inspection_increases_total_to_five(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $id = $this->summary($this->budi)->id;
            $this->queueInspection($browser);
            $this->assertFourSources();
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '4'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOP.' tbody td:nth-child(5)', '2'))
                ->tap($this->exactSapValue(self::TOP_POINTS, '5 pts'))->tap($this->sapEvidence('TC-06'));
            $this->assertDatabaseHas('history_sap', ['id' => $id, 'inspection_count' => 2, 'total_points' => 5]);
            $this->assertSame(5, SapEntry::where('period', self::DECEMBER)->count());
        });
    }

    public function test_tc07_two_refreshes_keep_a_single_point(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->earnPointsViaChrome($browser, $this->budi, 1);
            $this->openSap($browser);
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'))->tap($this->sapEvidence('TC-07'));
            $this->assertDatabaseCount('pencapaian', 1);
            $this->assertSame(1, $this->summary($this->budi)->total_points);
        });
    }

    public function test_tc08_november_refresh_preserves_october(): void
    {
        $this->browse(function (Browser $browser): void {
            $report = $this->withSapClock('2026-10-31 16:59:59', function () use ($browser): HazardReport {
                $report = $this->reportsViaChrome($browser, $this->budi, app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin(), 1, self::OCTOBER)[0];
                $this->logoutViaUi($browser);

                return $report;
            });
            $october = $this->summary($this->budi, self::OCTOBER)->getAttributes();
            $this->openSap($browser, 11)->tap($this->exactSapValue(self::TOTAL, '0'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOTAL, '0'))->assertSee(self::EMPTY_TOP)->tap($this->sapEvidence('TC-08'))->pause($this->demoMilliseconds(12));
            $browser->select('#selectMonth', '10')->pause($this->demoMilliseconds(10))->click('#btnFilterSubmit')
                ->waitFor(self::TOP)->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
            $this->scrollTo($browser, self::TOP)->tap($this->sapEvidence('TC-08-october'));
            $this->assertSame($october, $this->summary($this->budi, self::OCTOBER)->getAttributes());
            $entry = SapEntry::sole();
            $this->assertSame($report->id, $entry->source_id);
            $this->assertSame($this->budi->id, $entry->user_id);
            $this->assertSame(SapCalculationService::ACTIVITY_HAZARD, $entry->activity);
            $this->assertSame(1, $entry->points);
            $this->assertFalse($entry->is_void);
            $this->assertSame(self::OCTOBER, $entry->period->toDateString());
        });
    }

    public function test_tc09_draft_talk_does_not_appear_in_totals(): void
    {
        $this->browse(function (Browser $browser): void {
            $talk = $this->submitSafetyTalkViaPbi20($browser, $this->budi, self::TALK_TOPIC);
            $this->assertPendingTalkWithoutPoints($talk);
            $browser->tap($this->sapEvidence('TC-09-pending'));
            $this->refreshSap($this->openSap($browser))->tap($this->exactSapValue(self::TOTAL, '0'))
                ->assertSee(self::EMPTY_TOP)->tap($this->sapEvidence('TC-09'));
            $this->assertPendingTalkWithoutPoints($talk->refresh());
        });
        $this->assertZero($this->budi);
    }

    public function test_tc10_only_the_accepted_november_submission_counts(): void
    {
        $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $clock = storage_path('framework/testing/'.DB::connection()->getTablePrefix().'tc10');
        File::ensureDirectoryExists(dirname($clock));
        try {
            $this->browse(function (Browser $browser) use ($verifier, $clock): void {
                File::put($clock, '2026-11-10 04:00:00');
                $report = $this->reportsViaChrome($browser, $this->sari, $verifier, 1, self::NOVEMBER)[0];
                $this->logoutViaUi($browser);
                $this->assertSame(0, $this->budi->sapEntries()->count());
                foreach ([false, true] as $valid) {
                    File::put($clock, $valid ? '2026-11-30 16:59:59' : '2026-11-15 04:00:00');
                    $submission = $this->submitRepairInBrowser($browser, $report, $this->budi, $valid);
                    $this->assertSame(0, $this->budi->sapEntries()->count());
                    $this->assertSame($valid ? 2 : 1, $report->resolutions()->count());
                    $card = '#pengajuan-'.$submission->id;
                    $browser->waitFor($card)->scrollIntoView($card)->assertSeeIn($card, 'Menunggu Verifikasi')
                        ->pause($this->demoMilliseconds(5))->tap($this->sapEvidence($valid ? 'TC-10-03-pengajuan-ulang' : 'TC-10-01-menunggu'));
                    $this->logoutViaUi($browser);
                    File::put($clock, $valid ? '2026-12-01 01:00:00' : '2026-11-16 04:00:00');
                    $this->verifyRepairInBrowser($browser, $report, $submission, $verifier, $valid,
                        $valid ? 'TC-10-04-diterima' : 'TC-10-02-ditolak');
                    $this->assertSame($valid ? 1 : 0, $this->budi->sapEntries()->count());
                    $this->recordSapStage($valid ? 'Pengajuan ulang diterima' : 'Pengajuan ditolak');
                    $this->logoutViaUi($browser);
                }
                $this->assertSame('2026-12-01', $submission->reviewed_at->toDateString());
                $this->assertNovemberResolution($submission->id);
                $this->openSap($browser, 11)->type('#inputSearch', 'Budi')->pause($this->demoMilliseconds(5))
                    ->click('#btnFilterSubmit')->waitForTextIn(self::TOP, $this->budi->name)
                    ->assertDontSeeIn(self::TOP, $this->sari->name)
                    ->tap($this->exactSapValue(self::TOP.' tbody td:nth-child(7)', '1'))->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
                $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(6))->tap($this->sapEvidence('TC-10'));

                $this->refreshSap($this->openSap($browser, 12))
                    ->tap($this->exactSapValue(self::TOTAL, '0'))->assertSee(self::EMPTY_TOP)
                    ->assertSelected('#selectMonth', '12')->tap($this->sapEvidence('TC-10-december'));
                $this->assertZero($this->budi);
                $this->assertNovemberResolution($submission->id);
            });
        } finally {
            File::delete($clock);
        }
    }

    public function test_tc11_january_without_summaries_shows_empty_state(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $before = $this->snapshot();
            $this->openSap($browser)->select('#selectMonth', '1')->pause($this->demoMilliseconds(10))
                ->select('#selectYear', '2025')->pause($this->demoMilliseconds(10))
                ->click('#btnFilterSubmit')->waitForText(self::EMPTY_TOP)->pause($this->demoMilliseconds(14))
                ->assertQueryStringHas('month', '1')->assertQueryStringHas('year', '2025')
                ->assertSeeIn(self::UPDATED, 'belum pernah diperbarui')->tap($this->exactSapValue(self::TOTAL, '0'))
                ->tap($this->exactSapValue(self::PARTICIPATING, '0 / 0'))->tap($this->exactSapValue('#statAveragePoints', '0'))->tap($this->sapEvidence('TC-11'));
            $this->assertSame($before, $this->snapshot());
        });
    }

    public function test_tc12_refresh_failure_preserves_every_summary_and_timestamp(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->earnPointsViaChrome($browser, $this->budi, 91));
            $this->assertDatabaseCount('pencapaian', 91);
            $this->queueInspection($browser);
            $before = $this->snapshot();
            $prefix = DB::connection()->getTablePrefix();
            DB::unprepared("CREATE TRIGGER {$prefix}fail_refresh BEFORE INSERT ON {$prefix}history_sap FOR EACH ROW
            BEGIN
                IF NEW.user_id = {$this->sari->id} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ST27 rollback';
                END IF;
            END");
            try {
                $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '91'))->assertSeeIn(self::UPDATED, self::DISPLAY_TIME);
                $this->refreshSap($browser, false)->tap($this->exactSapValue(self::TOTAL, '91'))
                    ->assertSeeIn(self::UPDATED, self::DISPLAY_TIME)->tap($this->sapEvidence('TC-12'));
            } finally {
                DB::unprepared("DROP TRIGGER {$prefix}fail_refresh");
            }
            $this->assertSame($before, $this->snapshot());
            $this->assertManualLog('failed');
        });
    }

    public function test_tc13_failed_automatic_job_keeps_the_previous_figures(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->fourActivitiesViaChrome($browser));
            $before = $this->snapshot();
            $this->openSap($browser)->tap($this->exactSapValue(self::TOP_POINTS, '4 pts'));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(16));
            $this->ensureLoggedInAs($browser, $this->budi);
            $report = $this->submitHazardViaPbi11Form($browser, ...self::OIL_REPORT);
            $this->ensureLoggedInAs($browser, app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin());
            $this->queueBrowserActivity(fn () => $this->verifyHazardViaPbi14Form($browser, $report));
            $this->assertSame(HazardReport::STATUS_OPEN, $report->refresh()->status);

            // Gangguan baca disimulasikan hanya saat worker memproses laporan dari Chrome.
            $collector = $this->createStub(SapActivityCollector::class);
            $collector->method('collectForUser')->willThrowException(new RuntimeException(self::READ_ERROR));
            $this->app->instance(SapActivityCollector::class, $collector);
            $job = Queue::connection('database')->pop(DB::connection()->getTablePrefix().'sap');
            $this->assertNotNull($job);
            $job->fire();
            $this->assertAutomaticFailure($report);
            $this->openSap($browser)->waitFor(self::TOP)->pause($this->demoMilliseconds(14))
                ->tap($this->exactSapValue(self::TOP_POINTS, '4 pts'))
                ->assertSeeIn(self::UPDATED, self::DISPLAY_TIME);
            $this->scrollTo($browser, self::TOP)->tap($this->sapEvidence('TC-13'));
            $this->assertSame($before, $this->snapshot());
        });
    }

    public function test_tc14_second_click_is_ignored_during_submission(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $this->openSap($browser)->assertEnabled(self::BUTTON)->pause($this->demoMilliseconds(12));
            $browser->script(<<<'JS'
                const form = document.querySelector('#formRecalculateSap');
                form.addEventListener('submit', () => {
                    const button = document.querySelector('#btnRecalculateSap');
                    sessionStorage.setItem('pending', JSON.stringify([button.disabled, button.innerText.trim()]));
                    button.click();
                }, { once: true });
                form.addEventListener('submit', () => {
                    sessionStorage.setItem('submits', String(Number(sessionStorage.getItem('submits')) + 1));
                });
            JS);
            $this->refreshSap($browser)
                ->assertScript("JSON.parse(sessionStorage.getItem('pending'))", [true, 'Memperbarui...'])
                ->assertScript("sessionStorage.getItem('submits')", '1')
                ->assertSeeIn(self::BUTTON, 'Hitung Ulang SAP')->tap($this->sapEvidence('TC-14'));
            $this->assertManualLog();
        });
    }

    public function test_tc15_guest_and_employee_cannot_use_admin_actions(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $before = $this->snapshot();
            $browser->visitRoute('sap.index')->waitForLocation('/login')->assertMissing(self::BUTTON)->tap($this->sapEvidence('TC-15-guest'))->pause($this->demoMilliseconds(12));
            $this->tryUnauthorizedRefresh($browser, 302);
            $this->ensureLoggedInAs($browser, $this->budi)->visitRoute('sap.mine', self::PERIOD)
                ->waitFor(self::PERSONAL_POINTS)->tap($this->exactSapValue(self::PERSONAL_POINTS, '4 poin'))->assertMissing(self::BUTTON)->tap($this->sapEvidence('TC-15-personal'))->pause($this->demoMilliseconds(16));
            $this->tryUnauthorizedRefresh($browser, 403);
            $browser->visitRoute('sap.index')->waitForText('403')->assertMissing(self::BUTTON)->tap($this->sapEvidence('TC-15'));
            $this->assertSame($before, $this->snapshot());
            $this->assertSame(0, DB::table('sap_log_perhitungan')->where('trigger_type', 'manual_refresh')->count());
        });
    }

    private function tryUnauthorizedRefresh(Browser $browser, int $expectedStatus): void
    {
        $browser->script(<<<'JS'
            const token = document.querySelector('input[name="_token"]')?.value
                ?? document.querySelector('meta[name="csrf-token"]').content;
            fetch('/sap/recalculate', {
                method: 'POST',
                body: new URLSearchParams({_token: token, month: '12', year: '2026'})
            }).then(response => {
                window.refreshStatus = response.redirected && new URL(response.url).pathname === '/login'
                    ? 302 : response.status;
            });
        JS);
        $browser->waitUntil('window.refreshStatus !== undefined')->assertScript('window.refreshStatus', $expectedStatus);
    }

    private function submitCableReport(Browser $browser): HazardReport
    {
        $this->ensureLoggedInAs($browser, $this->budi);
        $report = $this->submitHazardViaPbi11Form($browser, ...self::CABLE_REPORT);
        $this->assertSame($this->budi->id, $report->reporter_id);
        $this->assertSame(HazardReport::STATUS_PENDING, $report->status);
        $this->assertSame(1, $report->photos()->count());
        $this->assertDatabaseCount('pencapaian', 0);

        return $report;
    }

    public function test_tc16_deleted_report_is_not_counted_again(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->assertBudiStartsWithoutReports();
            $initial = $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER);
            $this->ensureLoggedInAs($browser, $this->budi)->visitRoute('sap.mine', self::PERIOD)
                ->waitFor(self::PERSONAL_POINTS)->tap($this->exactSapValue(self::PERSONAL_POINTS, '0 poin'))
                ->tap($this->sapEvidence('TC-16-initial'));
            $report = $this->submitCableReport($browser);
            $this->assertDatabaseMissing('history_sap', ['user_id' => $this->budi->id, 'period' => self::DECEMBER]);
            $browser->visitRoute('hazards.show', $report)->waitForText('Menunggu Verifikasi')
                ->tap($this->sapEvidence('TC-16-pending'));
            $pending = $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER);
            $this->printSapAuditComparison('ST-27 TC-16 / Awal dan menunggu verifikasi', $initial, $pending);
            $verifier = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
            $this->ensureLoggedInAs($browser, $verifier);
            $this->verifyHazardViaPbi14Form($browser, $report);
            $this->assertSame($verifier->id, $report->refresh()->verified_by);
            $entry = SapEntry::sole();
            $this->assertSame($report->id, $entry->source_id);
            $this->assertSame($this->budi->id, $entry->user_id);
            $this->assertFalse($entry->is_void);
            $this->assertSame(1, $this->summary($this->budi)->total_points);
            $before = $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER);
            $this->printSapAuditComparison('ST-27 TC-16 / Menunggu menjadi Open', $pending, $before);
            $this->openSap($browser)->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'))->tap($this->sapEvidence('TC-16-open'));

            $browser->visitRoute('hazards.index')
                ->waitFor('@delete-report-'.$report->id)->click('@delete-report-'.$report->id)
                ->waitFor('#deleteModal')->type('#deleteReason', 'Laporan ganda dengan laporan sebelumnya')
                ->assertVisible('#deleteModal')->pause($this->demoMilliseconds(4))->tap($this->sapEvidence('TC-16-arsip'))
                ->click('@confirm-delete')->waitForText('Laporan bahaya berhasil dihapus.');
            $this->assertSoftDeleted($report);
            $this->assertZero($this->budi);
            $this->openSap($browser)->assertSee(self::EMPTY_TOP)->tap($this->exactSapValue(self::TOTAL, '0'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOTAL, '0'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOTAL, '0'))->tap($this->sapEvidence('TC-16'));
            $this->assertTrue($entry->refresh()->is_void);
            $this->assertDatabaseCount('pencapaian', 1);
            $archived = $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER);
            $this->printSapAuditComparison('ST-27 TC-16 / Arsip dan dua kali hitung ulang', $before, $archived);

            $browser->visitRoute('hazards.index', ['archive' => 1])
                ->waitFor('@restore-report-'.$report->id)->click('@restore-report-'.$report->id)
                ->waitFor('#restoreModal')->assertVisible('#restoreModal')
                ->pause($this->demoMilliseconds(4))->tap($this->sapEvidence('TC-16-pulihkan'))->click('@confirm-restore')
                ->waitForText('Laporan bahaya berhasil dipulihkan.');
            $this->assertNotSoftDeleted($report);
            $this->assertSame(1, $this->summary($this->budi)->total_points);
            $this->openSap($browser)->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
            $this->refreshSap($browser)->tap($this->exactSapValue(self::TOTAL, '1'))->tap($this->sapEvidence('TC-16-restored'));
            $this->assertFalse($entry->refresh()->is_void);
            $this->assertDatabaseCount('pencapaian', 1);
            $this->printSapAuditComparison('ST-27 TC-16 / Pulihkan dan hitung ulang', $archived,
                $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER));
        });
    }

    /**
     * ST-27 TC-17: Pembuktian bobot poin dibaca dinamis dari tabel database sap_point_rules.
     * Alur: 4 sumber valid bobot 1/1/1/1 = 4 pts -> ubah bobot DB jadi 3/2/2/5 -> Hitung Ulang -> 12 pts.
     */
    public function test_tc17_dynamic_point_weights_from_database_change_total_points(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->fourActivitiesViaChrome($browser);
            $auditTables = ['sap_point_rules', 'pencapaian', 'history_sap', 'sap_log_perhitungan'];
            $beforeAudit = $this->captureSapAuditState($auditTables, self::DECEMBER);
            // BEFORE: 4 aktivitas valid dengan bobot bawaan 1 -> total 4 pts.
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '4'))->tap($this->exactSapValue(self::TOP_POINTS, '4 pts'));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(10))->tap($this->sapEvidence('TC-17-before-4pts'));

            $november = $this->novemberPointState();
            $rules = $this->setDecemberPointWeights();

            // AFTER: Klik Hitung Ulang SAP -> kolom aktivitas tetap 1/1/1/1, total poin naik 4 -> 12 pts.
            $this->refreshSap($browser)
                ->tap($this->exactSapValue(self::TOTAL, '12'))
                ->tap($this->exactSapValue(self::TOP_POINTS, '12 pts'));
            foreach ([4, 5, 6, 7] as $column) {
                $browser->tap($this->exactSapValue(self::TOP." tbody td:nth-child({$column})", '1'));
            }
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(10))->tap($this->sapEvidence('TC-17'));

            $this->assertSame([1, 1, 1, 1, 12], array_values($this->summary($this->budi)->only(self::COUNTS)));
            $this->assertSame($november, $this->novemberPointState());
            foreach ($rules as $activity => $rule) {
                $this->assertDatabaseHas('pencapaian', [
                    'period' => self::DECEMBER,
                    'user_id' => $this->budi->id,
                    'activity' => $activity,
                    'point_rule_id' => $rule->id,
                    'points' => $rule->points,
                    'is_void' => false,
                ]);
            }
            $this->printSapAuditComparison('ST-27 TC-17 (Bobot DB sap_point_rules: 1/1/1/1 = 4 pts -> 3/2/2/5 = 12 pts)', $beforeAudit, $this->captureSapAuditState($auditTables, self::DECEMBER));
        });
    }

    /**
     * ST-27 TC-18: Konektivitas PBI-11 (Buat Laporan) -> PBI-14 (Verifikasi) -> PBI-23 (Poin Otomatis).
     */
    public function test_tc18_pbi11_hazard_form_and_pbi14_verification_add_sap_points(): void
    {
        $hazardAdmin = app(Pbi21Pbi22SafetyTalkSeeder::class)->verificationAdmin();
        $beforeAudit = $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER);

        $this->browse(function (Browser $browser) use ($hazardAdmin): void {
            // BEFORE: Admin login via /login -> Budi belum punya aktivitas -> /sap menampilkan 0 pts.
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '0'))->assertSee(self::EMPTY_TOP)
                ->pause($this->demoMilliseconds(5))->tap($this->sapEvidence('TC-18-before-0pts'));

            // AKSI 1 (Form PBI-11): Logout -> Budi login via /login -> kirim laporan -> pending_verification -> poin tetap 0.
            $report = $this->submitCableReport($browser);

            // AKSI 2 (Form PBI-14): Logout -> Admin Verifikator login via /login -> verifikasi laporan -> Open -> poin otomatis masuk!
            $this->ensureLoggedInAs($browser, $hazardAdmin);
            $this->verifyHazardViaPbi14Form($browser, $report);

            // AFTER: Admin buka /sap -> Budi langsung tampil 1 pts (hazard_count = 1) tanpa refresh manual.
            $browser->visitRoute('sap.index', self::PERIOD)
                ->waitFor(self::TOP)
                ->tap($this->exactSapValue(self::TOTAL, '1'))
                ->assertSeeIn(self::TOP, $this->budi->name)
                ->tap($this->exactSapValue(self::TOP.' tbody td:nth-child(4)', '1'))
                ->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(6))->tap($this->sapEvidence('TC-18'));

            $entryId = SapEntry::sole()->id;
            $this->assertSingleReportPoint($report, HazardReport::STATUS_OPEN, $entryId);
            $repair = $this->submitRepairInBrowser($browser, $report, $this->sari);
            $this->verifyRepairInBrowser($browser, $report, $repair, $hazardAdmin, true, 'TC-18-accepted');
            foreach ([HazardReport::STATUS_IN_PROGRESS, HazardReport::STATUS_CLOSED] as $status) {
                $browser->visitRoute('hazards.show', $report)->waitForLink('Ubah Status')
                    ->waitForReload(fn (Browser $page) => $page->clickLink('Ubah Status'))
                    ->waitFor('#ubah-status select')->scrollIntoView('#ubah-status select')
                    ->select('#ubah-status select', $status)->assertSelected('status', $status)
                    ->pause($this->demoMilliseconds(4))
                    ->waitForReload(fn (Browser $page) => $page->click('#ubah-status button[type="submit"]'))
                    ->waitForText('Status laporan berhasil diperbarui.')
                    ->assertSeeIn('.page-head', HazardReport::STATUS_LABELS[$status])
                    ->tap($this->sapEvidence('TC-18-'.$status));
                $this->assertSingleReportPoint($report, $status, $entryId);
                $this->assertSame(1, $this->summary($this->sari)->total_points);
            }
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '2'))
                ->assertSeeIn(self::TOP, $this->budi->name)->assertSeeIn(self::TOP, $this->sari->name)
                ->tap($this->exactSapValue(self::TOP.' tr[data-rank="1"] .badge-points', '1 pts'))
                ->tap($this->exactSapValue(self::TOP.' tr[data-rank="2"] .badge-points', '1 pts'));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(5))->tap($this->sapEvidence('TC-18-final'));
        });

        $this->assertSame([1, 0, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->printSapAuditComparison('ST-27 TC-18 (Login Visual + E2E PBI-11 -> PBI-14 -> PBI-23: Budi 0 -> 1 -> 1 -> 1, Sari 1 poin penyelesaian)', $beforeAudit, $this->captureSapAuditState(self::AUDIT_TABLES, self::DECEMBER));
    }

    /**
     * ST-27 TC-19: Inspeksi Harian hanya boleh diisi Karyawan (Admin 403), dan poin masuk saat dikirim.
     */
    public function test_tc19_pbi17_submission_earns_one_point_and_pbi25_review_keeps_it(): void
    {
        $auditTables = ['daily_inspection', 'pencapaian', 'history_sap', 'sap_log_perhitungan'];
        $beforeAudit = [];

        $this->browse(function (Browser $browser) use (&$beforeAudit, $auditTables): void {
            // 1. Admin login via /login dan diblokir 403 saat mencoba membuka form buat inspeksi harian.
            $this->ensureLoggedInAs($browser, $this->admin)
                ->visitRoute('daily-inspections.create')
                ->waitForText('403')
                ->pause($this->demoMilliseconds(4));

            $beforeAudit = $this->captureSapAuditState($auditTables, self::DECEMBER);
            $this->ensureLoggedInAs($browser, $this->budi);
            $inspection = $this->submitDailyInspectionViaPbi17Form($browser);
            $this->assertSame('submitted', $inspection->status);
            $this->assertDatabaseCount('inspection_answer', 5);
            $entry = SapEntry::sole();
            $this->assertSame($inspection->id, $entry->source_id);
            $this->assertSame($this->budi->id, $entry->user_id);
            $this->assertSame(1, $this->summary($this->budi)->total_points);
            $this->printSapAuditComparison('ST-27 TC-19 / Kirim inspeksi', $beforeAudit,
                $this->captureSapAuditState($auditTables, self::DECEMBER));
            $browser->visitRoute('sap.mine', self::PERIOD)->waitFor(self::PERSONAL_POINTS)
                ->tap($this->exactSapValue(self::PERSONAL_POINTS, '1 poin'))->tap($this->sapEvidence('TC-19-submitted'));

            $this->ensureLoggedInAs($browser, $this->admin);
            $reviewed = $this->reviewDailyInspectionViaPbi25Modal($browser, $inspection);
            $this->assertSame('closed', $reviewed->status);
            $this->assertSame($entry->id, SapEntry::sole()->id);

            // 4. AFTER: Buka /sap tanpa Refresh manual -> Budi otomatis tampil 1 pts (inspection_count = 1).
            $this->openSap($browser)
                ->tap($this->exactSapValue(self::TOTAL, '1'))
                ->assertSeeIn(self::TOP, $this->budi->name)
                ->tap($this->exactSapValue(self::TOP.' tbody td:nth-child(5)', '1'))
                ->tap($this->exactSapValue(self::TOP_POINTS, '1 pts'));
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(6))->tap($this->sapEvidence('TC-19'));
        });

        $this->assertSame([0, 1, 0, 0, 1], array_values($this->summary($this->budi)->only(self::COUNTS)));
        $this->printSapAuditComparison('ST-27 TC-19 (Login Visual + Admin 403 + PBI-17 kirim 0 ke 1, PBI-25 review tetap 1)', $beforeAudit, $this->captureSapAuditState($auditTables, self::DECEMBER));
    }

    public function test_tc20_cancelling_refresh_keeps_points_timestamp_and_log_unchanged(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->withSapClock(self::ORIGINAL_TIME, fn () => $this->fourActivitiesViaChrome($browser));
            $before = $this->snapshot();
            $logs = DB::table('sap_log_perhitungan')->orderBy('id')->pluck('id')->all();
            $this->openSap($browser)->tap($this->exactSapValue(self::TOTAL, '4'))
                ->assertSeeIn(self::UPDATED, self::DISPLAY_TIME)->tap($this->sapEvidence('TC-20-before'));
            $browser->script("window.sapRefreshCancelled = false;
                document.querySelector('#formRecalculateSap').addEventListener('submit', event => {
                    window.sapRefreshCancelled = event.defaultPrevented;
                });");
            $this->openSapRefreshDialog($browser, self::BUTTON);
            $browser->pause($this->demoMilliseconds(15))->dismissDialog()
                ->assertScript('window.sapRefreshCancelled', true)
                ->assertEnabled(self::BUTTON)->assertSeeIn(self::BUTTON, 'Hitung Ulang SAP')
                ->tap($this->exactSapValue(self::TOTAL, '4'))->assertSeeIn(self::UPDATED, self::DISPLAY_TIME)
                ->assertMissing('.alert-box.success');
            $this->scrollTo($browser, self::TOP)->pause($this->demoMilliseconds(6))->tap($this->sapEvidence('TC-20'));

            $this->assertSame($before, $this->snapshot());
            $this->assertSame($logs, DB::table('sap_log_perhitungan')->orderBy('id')->pluck('id')->all());
        });
    }
}
