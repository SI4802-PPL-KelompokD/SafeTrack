<?php

namespace Tests\Browser;

use App\Models\AturanKonversiPoin;
use App\Models\HazardReport;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Database\Seeders\DemoSeeder;
use Database\Seeders\Pbi24DuskSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\Concerns\UsesXamppTestTables;
use Tests\DuskTestCase;

class KonversiPoinSapTest extends DuskTestCase
{
    use UsesXamppTestTables;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->createIsolatedXamppTables();
        $this->seed(DemoSeeder::class);
        $this->admin = User::where('username', 'admin')->sole();
        $this->employee = User::where('username', 'karyawan')->sole();
        $this->hse = User::where('username', 'hse')->sole();
        $this->period = now(IdFormat::TZ)->startOfMonth()->toDateString();
    }

    private function activities(User $user, int $points): void
    {
        (new Pbi24DuskSeeder)->activities($user, $this->admin, $this->period, $points, $user->is($this->hse));
    }

    private function center(Browser $browser, string $selector): Browser
    {
        $browser->script("document.querySelector('{$selector}').scrollIntoView({block: 'center', behavior: 'instant'})");

        return $browser;
    }

    private function reward(int $threshold = 10, string $name = self::BIKE): void
    {
        AturanKonversiPoin::factory()->nonHseReward($threshold, $name)->create();
    }

    private function target(): void
    {
        AturanKonversiPoin::factory()->hseTarget(10)->create();
    }

    private function summary(User $user): SapMonthlySummary
    {
        return SapMonthlySummary::where('user_id', $user->id)->where('period', $this->period)->sole();
    }

    private function calculate(Browser $browser): Browser
    {
        $browser->loginAs($this->admin)->visitRoute('sap.index', [
            'year' => (int) substr($this->period, 0, 4),
            'month' => (int) substr($this->period, 5, 2),
        ])->waitFor(self::REFRESH);

        return $this->recalculate($browser);
    }

    private function recalculate(Browser $browser): Browser
    {
        $this->center($browser, self::REFRESH)->pause($this->demoMilliseconds(14));

        return $browser->waitForReload(function (Browser $page): void {
            $page->click(self::REFRESH)->waitForDialog()->pause($this->demoMilliseconds(9))->acceptDialog();
        }, 20)->waitFor('.alert-box.success')->assertSeeIn('.alert-box.success', 'Rekap pencapaian SAP berhasil diperbarui')->pause($this->demoMilliseconds(14));
    }

    private function personalDashboard(Browser $browser, User $employee): Browser
    {
        return $browser->loginAs($employee)->visitRoute('dashboard')->waitFor('[data-stat-card="sap"]')
            ->assertDontSee('Khusus admin')->assertDontSee('Aturan Konversi Poin dan Reward')
            ->assertMissing('#dashboardSidebar a[href="'.route('sap.index').'"]')
            ->assertPresent('#dashboardSidebar a[href="'.route('sap.mine').'"]');
    }

    private function assertSingleBike(int $points, string $case): void
    {
        $this->reward();
        $this->activities($this->employee, $points);
        $this->browse(function (Browser $browser) use ($points, $case): void {
            $this->calculate($browser)->assertSeeIn(self::TOP, self::BIKE)->pause($this->demoMilliseconds(12))
                ->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, $this->employee->name)
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(3)', $points.' pts')
                ->assertSeeIn(self::RESULTS.' tbody td:nth-child(4)', '10 pts')
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(12))->screenshot($case);
        });
        $summary = $this->summary($this->employee);
        $this->assertTrue($summary->reward_eligible);
        $this->assertSame($points, $summary->total_points);
        $this->assertSame($points === 10 ? [7, 2, 0, 1] : [10, 3, 0, 1],
            [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->assertSame($points, $summary->conversions()->sole()->poin_saat_konversi);
    }

    public function test_tc01_non_hse_exact_threshold(): void
    {
        $this->assertSingleBike(10, 'TC-01');
    }

    public function test_tc02_non_hse_above_threshold(): void
    {
        $this->assertSingleBike(14, 'TC-02');
    }

    public function test_tc03_exact_hse_target(): void
    {
        $this->target();
        $this->activities($this->hse, 10);
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->pause($this->demoMilliseconds(12))->assertSeeIn(self::RESULTS, self::TARGET)
                ->assertSeeIn(self::RESULTS, $this->hse->name)
                ->assertSeeIn(self::RESULTS, '10 pts')->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(12))->screenshot('TC-03');
        });
        $summary = $this->summary($this->hse);
        $this->assertTrue($summary->target_met);
        $this->assertFalse($summary->reward_eligible);
        $this->assertSame([6, 3, 1, 0], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
    }

    private function twoRewards(): void
    {
        $this->reward();
        $this->reward(25, self::VOUCHER);
        $this->activities($this->employee, 30);
    }

    public function test_tc04_both_rewards_are_recorded_without_spending_points(): void
    {
        $this->twoRewards();
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertSeeIn(self::TOTAL, '30')->pause($this->demoMilliseconds(12))
                ->assertCount(self::RESULTS.' tbody tr', 2)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::RESULTS, self::VOUCHER)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(12))->screenshot('TC-04');
        });
        $summary = $this->summary($this->employee);
        $this->assertSame(30, $summary->total_points);
        $this->assertSame([20, 5, 2, 3], [$summary->hazard_count, $summary->inspection_count, $summary->safety_talk_count, $summary->resolution_count]);
        $this->assertSame([10, 25], $summary->conversions->pluck('ambang_saat_konversi')->all());
    }

    public function test_tc05_two_refreshes_do_not_duplicate_a_conversion(): void
    {
        $this->reward();
        $this->activities($this->employee, 10);
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE);
            $before = KonversiPoinSap::sole()->getAttributes();
            $this->recalculate($browser)->assertCount(self::RESULTS.' tbody tr', 1)
                ->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-05');
            $this->assertSame($before, KonversiPoinSap::sole()->getAttributes());
        });
    }

    public function test_tc06_corrected_total_revokes_the_only_reward(): void
    {
        $this->reward();
        $this->activities($this->employee, 12);
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::TOTAL, '12');
            HazardReport::where('reporter_id', $this->employee->id)->orderBy('id')->limit(4)->delete();
            $this->recalculate($browser)->assertSeeIn(self::TOTAL, '8')
                ->assertSeeIn(self::TOP, self::BELOW)->assertPresent(self::EMPTY)
                ->assertSeeIn(self::EMPTY, 'Belum ada hasil konversi poin SAP pada periode ini')
                ->screenshot('TC-06');
        });
        $this->assertFalse($this->summary($this->employee)->reward_eligible);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    private function assertNoConversion(User $employee, int $points, string $case): void
    {
        $this->activities($employee, $points);
        $this->browse(function (Browser $browser) use ($points, $case): void {
            $this->calculate($browser)->assertSeeIn(self::TOTAL, (string) $points)
                ->assertSeeIn('#statTargetMet', '0 HSE')->assertSeeIn('#statTargetMet', '0 Reward')
                ->pause($this->demoMilliseconds(14))
                ->assertPresent(self::EMPTY)->assertMissing(self::RESULTS);
            if ($case === 'TC-07') {
                $browser->assertSeeIn(self::TOP, self::BELOW);
            }
            $browser->scrollIntoView(self::EMPTY)->screenshot($case);
        });
        $summary = $this->summary($employee);
        $this->assertSame($points, $summary->total_points);
        $this->assertFalse($summary->reward_eligible);
        $this->assertNull($summary->target_met);
        $this->assertDatabaseCount('konversi_poin_sap', 0);
    }

    public function test_tc07_below_threshold(): void
    {
        $this->reward();
        $this->assertNoConversion($this->employee, 9, 'TC-07');
    }

    public function test_tc08_without_rules(): void
    {
        $this->assertNoConversion($this->employee, 10, 'TC-08');
    }

    public function test_tc09_inactive_rule(): void
    {
        AturanKonversiPoin::factory()->nonHseReward()->nonaktif()->create();
        $this->assertNoConversion($this->employee, 10, 'TC-09');
    }

    public function test_tc10_non_hse_cannot_earn_hse_target(): void
    {
        $this->target();
        $this->assertNoConversion($this->employee, 10, 'TC-10');
    }

    public function test_tc11_hse_cannot_earn_reward(): void
    {
        $this->reward();
        $this->assertNoConversion($this->hse, 10, 'TC-11');
    }

    public function test_tc12_conversion_failure_keeps_the_point_and_allows_retry(): void
    {
        $this->reward(1);
        $this->activities($this->employee, 1);
        $prefix = DB::connection()->getTablePrefix();
        DB::unprepared("CREATE TRIGGER {$prefix}fail_conversion BEFORE INSERT ON {$prefix}konversi_poin_sap
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ST28 TC-12'");
        $this->browse(function (Browser $browser) use ($prefix): void {
            try {
                $this->calculate($browser)->assertSeeIn(self::TOTAL, '1')
                    ->assertPresent(self::EMPTY)->screenshot('TC-12')->pause($this->demoMilliseconds(9));
                $summary = $this->summary($this->employee);
                $this->assertSame(1, $summary->total_points);
                $this->assertFalse($summary->reward_eligible);
                $this->assertDatabaseCount('konversi_poin_sap', 0);
            } finally {
                DB::unprepared("DROP TRIGGER {$prefix}fail_conversion");
            }
            $this->recalculate($browser)->assertSeeIn(self::RESULTS, self::BIKE)->scrollIntoView(self::RESULTS)->screenshot('TC-12-retry');
            $this->assertTrue($this->summary($this->employee)->reward_eligible);
        });
    }

    public function test_tc13a_non_hse_conversion_rewards_display_on_sap_and_employee_dashboard(): void
    {
        $this->twoRewards();
        $this->reward(50, 'Jaket K3');
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertSeeIn(self::TOP, $this->employee->name)
                ->assertSeeIn(self::TOP, self::BIKE)->assertSeeIn(self::TOP, self::VOUCHER)
                ->assertSeeIn(self::RESULTS, self::BIKE)->assertSeeIn(self::RESULTS, self::VOUCHER)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(18));
            $this->personalDashboard($browser, $this->employee)->pause($this->demoMilliseconds(10))->assertSee('Hak Reward K3')
                ->assertSeeIn(self::PERSONAL_REWARDS, 'Sepeda (10 pts)')
                ->assertSeeIn(self::PERSONAL_REWARDS, self::VOUCHER.' (25 pts)')
                ->assertSee('Menuju: Jaket K3')->assertSee('30 / 50 poin')->assertDontSee('🎁');
            $this->center($browser, self::PERSONAL_REWARDS)->screenshot('TC-13a');
        });
    }

    public function test_tc13b_hse_conversion_target_displays_on_sap_and_hse_dashboard(): void
    {
        $this->target();
        $this->activities($this->hse, 12);
        SapTarget::create([
            'user_id' => $this->hse->id, 'period' => $this->period,
            'activity' => SapCalculationService::ACTIVITY_HAZARD, 'target_count' => 15,
            'created_by' => $this->admin->id,
        ]);
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertSeeIn('#hseAchievementTable', $this->hse->name)
                ->assertSeeIn('#hseAchievementTable', self::TARGET)
                ->assertSeeIn(self::RESULTS, $this->hse->name)->assertSeeIn(self::RESULTS, self::TARGET)
                ->scrollIntoView(self::RESULTS)->pause($this->demoMilliseconds(18));
            $this->personalDashboard($browser, $this->hse)->pause($this->demoMilliseconds(10))
                ->assertSeeIn(self::PERSONAL_TARGET, 'Target K3 (HSE)')
                ->assertSeeIn(self::PERSONAL_TARGET, self::TARGET)
                ->assertSee('Ambang 10 pts (tercapai pada 12 pts)')->assertDontSee('🎁')
                ->assertSee('12 / 15 (80%)');
            $this->center($browser, self::PERSONAL_TARGET)->screenshot('TC-13b');
        });
    }

    public function test_tc13c_revoked_conversion_updates_ui_when_points_drop_below_threshold(): void
    {
        $this->twoRewards();
        $this->browse(function (Browser $browser): void {
            $this->calculate($browser)->assertCount(self::RESULTS.' tbody tr', 2);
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
    }

    public function test_tc14_guest_redirected_and_employee_isolated_to_own_conversion(): void
    {
        $other = User::factory()->create(['name' => 'Karyawan Lain', 'department_id' => $this->employee->department_id]);
        $this->reward();
        $this->reward(25, 'Motor Mini');
        $this->activities($this->employee, 10);
        $this->activities($other, 25);

        $this->browse(function (Browser $browser): void {
            $browser->visitRoute('sap.index')->waitForLocation('/login')->pause($this->demoMilliseconds(8))
                ->visitRoute('dashboard')->waitForLocation('/login')->pause($this->demoMilliseconds(8));
            $this->calculate($browser)->assertSeeIn(self::RESULTS, 'Karyawan Lain')
                ->assertSeeIn(self::RESULTS, 'Motor Mini');
            $before = KonversiPoinSap::orderBy('id')->get()->toArray();
            $this->personalDashboard($browser, $this->employee)
                ->assertSeeIn(self::PERSONAL_REWARDS, self::BIKE)
                ->assertDontSeeIn(self::PERSONAL_REWARDS, 'Motor Mini')->assertDontSee('Karyawan Lain')
                ->assertDontSee(self::TARGET)->screenshot('TC-14-pribadi')->pause($this->demoMilliseconds(23))
                ->visitRoute('sap.index')->waitForText('403')->assertDontSee('Pencapaian SAP Karyawan')
                ->assertMissing(self::RESULTS)->screenshot('TC-14');
            $this->assertSame($before, KonversiPoinSap::orderBy('id')->get()->toArray());
        });
    }
}
