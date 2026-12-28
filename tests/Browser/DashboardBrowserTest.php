<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\User;
use App\Services\DashboardService;
use Database\Seeders\DashboardDummySeeder;
use Database\Seeders\DemoSeeder;
use Facebook\WebDriver\WebDriverBy;
use Illuminate\Support\Facades\Cache;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * Pengujian Otomatis Browser Chrome (Laravel Dusk) untuk Dashboard UC-05 (TC-01 s.d. TC-04).
 * Terhubung langsung ke database MySQL untuk memverifikasi data aktual setiap role.
 */
class DashboardBrowserTest extends DuskTestCase
{
    protected const DEMO_PASS = 'DemoOnly!2026';

    protected const ADMIN_USER = 'admin';
    protected const HSE_USER = 'hse';
    protected const EMPLOYEE_USER = 'karyawan';

    /**
     * Konfigurasi jeda Slow-Motion (~15 detik / 15.000 ms per Test Case).
     */
    protected const TARGET_TC_DURATION_MS = 15000;
    protected const SLOW_MO_CHAR_MS = 45;
    protected const SLOW_MO_FIELD_MS = 500;
    protected const SLOW_MO_SUBMIT_MS = 700;
    protected const SLOW_MO_SCROLL_MS = 900;
    protected const SLOW_MO_RESULT_MS = 1200;

    protected float $tcStartedAt = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tcStartedAt = microtime(true);
        Cache::flush();

        if (! User::where('username', self::ADMIN_USER)->exists()) {
            $this->seed(DemoSeeder::class);
        }

        if (! HazardReport::where('client_request_id', 'like', 'dash-dummy-%')->exists()) {
            $this->seed(DashboardDummySeeder::class);
        }
    }

    /**
     * Mengambil data aktual dari database menggunakan DashboardService sebagai pembanding.
     *
     * @return array<string, mixed>
     */
    protected function fetchExpectedFromDb(string $username): array
    {
        $user = User::with('department')->where('username', $username)->firstOrFail();

        return app(DashboardService::class)->getDashboardData($user);
    }

    protected function typeSlowly(Browser $browser, string $selector, string $text): void
    {
        $element = $browser->driver->findElement(WebDriverBy::cssSelector($selector));
        $element->click();
        $browser->pause(120);

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($chars as $char) {
            $element->sendKeys($char);
            $browser->pause(self::SLOW_MO_CHAR_MS);
        }

        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function loginAs(Browser $browser, string $username, string $password = self::DEMO_PASS): void
    {
        $browser->driver->manage()->deleteAllCookies();

        $browser->visit('/login')
            ->waitFor('#login', 10)
            ->pause(self::SLOW_MO_FIELD_MS)
            ->clear('#login');

        $this->typeSlowly($browser, '#login', $username);

        $browser->clear('#password');
        $this->typeSlowly($browser, '#password', $password);

        $browser->pause(self::SLOW_MO_SUBMIT_MS)
            ->click('#btnSubmitLogin')
            ->waitForLocation('/dashboard', 10)
            ->waitFor('[data-stat-card="hazards"]', 10)
            ->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function scrollThroughDashboard(Browser $browser): void
    {
        $browser->script('window.scrollTo({ top: 380, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_SCROLL_MS);
        $browser->script('window.scrollTo({ top: 820, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_SCROLL_MS);
        $browser->script('window.scrollTo({ top: 0, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    protected function finishTestCasePace(Browser $browser): void
    {
        $browser->pause(self::SLOW_MO_RESULT_MS);

        $elapsedMs = (int) round((microtime(true) - $this->tcStartedAt) * 1000);
        $remainingMs = self::TARGET_TC_DURATION_MS - $elapsedMs;

        if ($remainingMs > 0) {
            $browser->pause($remainingMs);
        }
    }

    /**
     * TC-01: Karyawan Non-HSE melihat dashboard miliknya sendiri.
     */
    public function test_tc_01_karyawan_non_hse_sees_own_dashboard(): void
    {
        $expected = $this->fetchExpectedFromDb(self::EMPLOYEE_USER);

        $this->browse(function (Browser $browser) use ($expected) {
            $this->loginAs($browser, self::EMPLOYEE_USER);

            $browser->assertPathIs('/dashboard')
                ->assertSee('Laporan Bahaya Saya')
                ->assertSeeIn('[data-stat-card="hazards"] .card-stat-val', (string) $expected['summary']['hazards'])
                ->assertSeeIn('[data-stat-card="inspections"] .card-stat-val', (string) $expected['summary']['inspections'])
                ->assertSeeIn('[data-stat-card="safety-talks"] .card-stat-val', (string) $expected['summary']['safety_talks'])
                ->assertSeeIn('[data-stat-card="sap"] .card-stat-val', (string) $expected['sap']['total_points'])
                ->assertPresent('[data-chart="7-days"]')
                ->assertSee($expected['activity_chart']['total_7_days'] . ' aktivitas')
                ->assertSee('Pencapaian SAP Pribadi')
                ->assertDontSee('Pencapaian SAP Organisasi');

            if ($expected['latest_hazards']->isNotEmpty()) {
                $browser->assertSee($expected['latest_hazards']->first()->title);
            }

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-02: Karyawan Departemen HSE melihat dashboard beserta target bulanan.
     */
    public function test_tc_02_karyawan_hse_sees_dashboard_with_monthly_target(): void
    {
        $expected = $this->fetchExpectedFromDb(self::HSE_USER);

        $this->browse(function (Browser $browser) use ($expected) {
            $this->loginAs($browser, self::HSE_USER);

            $browser->assertPathIs('/dashboard')
                ->assertSee('Karyawan HSE')
                ->assertSeeIn('[data-stat-card="hazards"] .card-stat-val', (string) $expected['summary']['hazards'])
                ->assertSeeIn('[data-stat-card="inspections"] .card-stat-val', (string) $expected['summary']['inspections'])
                ->assertSeeIn('[data-stat-card="safety-talks"] .card-stat-val', (string) $expected['summary']['safety_talks'])
                ->assertSeeIn('[data-stat-card="sap"] .card-stat-val', (string) $expected['sap']['total_points'])
                ->assertSee('Pencapaian SAP & Target Bulanan HSE')
                ->assertPresent('[data-hse-targets]')
                ->assertDontSee('Pencapaian SAP Organisasi');

            foreach ($expected['sap']['targets'] as $targetItem) {
                $expectedText = "{$targetItem['actual']} / {$targetItem['target']} ({$targetItem['percent']}%)";
                $browser->assertSeeIn('[data-hse-targets]', $expectedText);
            }

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-03: Admin melihat dashboard keseluruhan data seluruh pengguna.
     */
    public function test_tc_03_admin_sees_overall_dashboard_across_all_users(): void
    {
        $expected = $this->fetchExpectedFromDb(self::ADMIN_USER);

        $this->browse(function (Browser $browser) use ($expected) {
            $this->loginAs($browser, self::ADMIN_USER);

            $browser->assertPathIs('/dashboard')
                ->assertSee('Total Laporan Bahaya')
                ->assertSeeIn('[data-stat-card="hazards"] .card-stat-val', (string) $expected['summary']['hazards'])
                ->assertSeeIn('[data-stat-card="inspections"] .card-stat-val', (string) $expected['summary']['inspections'])
                ->assertSeeIn('[data-stat-card="safety-talks"] .card-stat-val', (string) $expected['summary']['safety_talks'])
                ->assertSeeIn('[data-stat-card="sap"] .card-stat-val', (string) $expected['sap']['total_points'])
                ->assertPresent('[data-chart="7-days"]')
                ->assertSee($expected['activity_chart']['total_7_days'] . ' aktivitas')
                ->assertSee('Pencapaian SAP Organisasi')
                ->assertSee('PERINGKAT POIN TERTINGGI BULAN INI');

            $columns = $browser->driver->findElements(
                WebDriverBy::cssSelector('[data-chart="7-days"] .bar-col')
            );
            $this->assertCount(7, $columns);

            if ($expected['sap']['leaderboard']->isNotEmpty()) {
                $topEntry = $expected['sap']['leaderboard']->first();
                $browser->assertSee($topEntry->user->name)
                    ->assertSee($topEntry->total_points . ' poin');
            }

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-04: Guest dialihkan ke halaman login.
     */
    public function test_tc_04_guest_is_redirected_to_login(): void
    {
        $this->browse(function (Browser $browser) {
            $browser->driver->manage()->deleteAllCookies();

            $browser->visit('/dashboard')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login')
                ->assertPresent('#login')
                ->assertPresent('#password');

            $this->finishTestCasePace($browser);
        });
    }
}
