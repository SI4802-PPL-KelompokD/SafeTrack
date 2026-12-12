<?php

namespace Tests\Browser;

use App\Models\Department;
use App\Models\HazardCategory;
use App\Models\HazardReport;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\DashboardService;
use Carbon\Carbon;
use Database\Seeders\DashboardDummySeeder;
use Database\Seeders\DemoSeeder;
use Facebook\WebDriver\WebDriverBy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * Pengujian Otomatis Browser Chrome (Laravel Dusk) untuk Dashboard UC-05.
 *
 * Seluruh test case (TC-01 s.d. TC-08) terhubung langsung ke database MySQL
 * dan membandingkan angka KPI, grafik 7 hari, target HSE, leaderboard SAP, serta daftar
 * aktivitas terbaru yang tampil di Chrome secara 1-ke-1 dengan data aktual di database.
 */
class DashboardBrowserTest extends DuskTestCase
{
    protected const DEMO_PASS = 'DemoOnly!2026';

    protected const ADMIN_USER = 'admin';
    protected const HSE_USER = 'hse';
    protected const EMPLOYEE_USER = 'karyawan';
    protected const EMPTY_USER = 'dusk_kosong';
    protected const EMPLOYEE_B_USER = 'dusk_karyawan_b';

    protected const SECRET_B_TITLE = 'Temuan Rahasia Khusus Karyawan B Dusk';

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

        $this->ensureDashboardDuskDataReady();
    }

    /**
     * Memastikan akun demo, data dummy 7 hari terakhir, akun kosong (TC-07),
     * dan akun Karyawan B (TC-06) tersedia di database aktif.
     */
    protected function ensureDashboardDuskDataReady(): void
    {
        if (! User::where('username', self::ADMIN_USER)->exists()) {
            $this->seed(DemoSeeder::class);
        }

        $hasDummy = HazardReport::where('client_request_id', 'like', 'dash-dummy-%')->exists();
        if (! $hasDummy) {
            $this->seed(DashboardDummySeeder::class);
        }

        $opsDeptId = Department::where('code', 'OPS')->value('id') ?? Department::value('id');
        $statusTable = Schema::hasTable('status_karyawan') ? 'status_karyawan' : 'employment_statuses';
        $nikTable = Schema::hasTable('nik') ? 'nik' : 'employee_registry';
        $permanentId = DB::table($statusTable)->where('code', 'permanent')->value('id')
            ?? DB::table($statusTable)->value('id');

        // 1. Akun kosong untuk TC-07 (pastikan 0 aktivitas di database)
        $emptyUser = $this->ensureUser($nikTable, 'DUSK-EMPTY-01', 'Karyawan Kosong Dusk', self::EMPTY_USER, $opsDeptId, $permanentId);
        HazardReport::where('reporter_id', $emptyUser->id)->delete();
        DB::table('daily_inspection')->where('inspector_id', $emptyUser->id)->delete();
        DB::table('safety_talk_attendees')->where('user_id', $emptyUser->id)->delete();
        DB::table('safety_talk_reads')->where('user_id', $emptyUser->id)->delete();
        DB::table('history_sap')->where('user_id', $emptyUser->id)->delete();

        // 2. Akun Karyawan B + 1 laporan rahasia di database untuk TC-06 (isolasi data)
        $employeeB = $this->ensureUser($nikTable, 'DUSK-EMPB-02', 'Karyawan B Dusk', self::EMPLOYEE_B_USER, $opsDeptId, $permanentId);
        $categoryId = HazardCategory::value('id') ?? HazardCategory::create([
            'code' => 'GEN',
            'name' => 'Umum',
            'is_active' => true,
        ])->id;
        $workAreaId = WorkArea::value('id');

        HazardReport::updateOrCreate(
            ['client_request_id' => 'dusk-dash-secret-b'],
            [
                'reporter_id' => $employeeB->id,
                'reporter_department_id' => $opsDeptId,
                'repair_department_id' => $opsDeptId,
                'category_id' => $categoryId,
                'work_area_id' => $workAreaId,
                'title' => self::SECRET_B_TITLE,
                'location' => 'Ruang Isolasi B',
                'description' => 'Data khusus milik Karyawan B untuk verifikasi isolasi TC-06.',
                'risk_level' => 'high',
                'status' => HazardReport::STATUS_OPEN,
                'reported_at' => Carbon::now(),
            ]
        );
    }

    protected function ensureUser(
        string $nikTable,
        string $nik,
        string $name,
        string $username,
        int $deptId,
        int $statusId
    ): User {
        $regId = DB::table($nikTable)->where('nik', $nik)->value('id');
        if (! $regId) {
            $regId = DB::table($nikTable)->insertGetId([
                'nik' => $nik,
                'full_name' => $name,
                'department_id' => $deptId,
                'employment_status_id' => $statusId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $user = User::where('username', $username)->first();
        if (! $user) {
            $user = User::create([
                'employee_registry_id' => $regId,
                'department_id' => $deptId,
                'name' => $name,
                'username' => $username,
                'email' => $username . '@safetrack.test',
                'password' => Hash::make(self::DEMO_PASS),
                'role' => 'employee',
                'is_active' => true,
            ]);
        }

        return $user;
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

    /**
     * Helper: Mengetik teks karakter demi karakter secara perlahan (slow-mo typing).
     */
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

    /**
     * Helper: Login melalui formulir /login dan menunggu masuk ke /dashboard.
     */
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

    /**
     * Helper: Scroll perlahan agar seluruh bagian dashboard terlihat di Chrome.
     */
    protected function scrollThroughDashboard(Browser $browser): void
    {
        $browser->script('window.scrollTo({ top: 380, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_SCROLL_MS);
        $browser->script('window.scrollTo({ top: 820, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_SCROLL_MS);
        $browser->script('window.scrollTo({ top: 0, behavior: "smooth" });');
        $browser->pause(self::SLOW_MO_FIELD_MS);
    }

    /**
     * Helper: Menjaga durasi tiap TC sekitar ~15 detik agar mudah diamati.
     */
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
     * TC-01: Akses GET /dashboard oleh akun Karyawan (Operasional / Non-HSE).
     * Membandingkan seluruh angka KPI, grafik 7 hari, laporan terbaru, & poin SAP dengan database.
     */
    public function test_tc_01_karyawan_operasional_dashboard_matches_database(): void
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
     * TC-02: Akses GET /dashboard oleh akun Karyawan Departemen HSE.
     * Membandingkan angka KPI, poin SAP, dan progres Target Bulanan HSE dengan tabel target_safety_talks.
     */
    public function test_tc_02_karyawan_hse_dashboard_and_targets_match_database(): void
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
     * TC-03: Akses GET /dashboard oleh akun Admin / Super Admin.
     * Membandingkan agregasi seluruh pengguna, poin SAP organisasi, dan peringkat #1 dengan database.
     */
    public function test_tc_03_admin_organization_dashboard_matches_database(): void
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
                ->assertSee('Pencapaian SAP Organisasi')
                ->assertSee('PERINGKAT POIN TERTINGGI BULAN INI');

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
     * TC-04: Grafik aktivitas keselamatan 7 hari terakhir merender 7 kolom tanggal
     * dengan total aktivitas yang cocok dengan data 7 hari terakhir di database.
     */
    public function test_tc_04_last_7_days_activity_chart_matches_database(): void
    {
        $expected = $this->fetchExpectedFromDb(self::ADMIN_USER);

        $this->browse(function (Browser $browser) use ($expected) {
            $this->loginAs($browser, self::ADMIN_USER);

            $browser->assertPresent('[data-chart="7-days"]')
                ->assertSee($expected['activity_chart']['total_7_days'] . ' aktivitas');

            $columns = $browser->driver->findElements(
                WebDriverBy::cssSelector('[data-chart="7-days"] .bar-col')
            );
            $dateLabels = $browser->driver->findElements(
                WebDriverBy::cssSelector('.bar-x-labels .bar-x-date')
            );
            $this->assertCount(7, $columns, 'Grafik 7 hari terakhir harus merender tepat 7 kolom harian.');
            $this->assertCount(7, $dateLabels, 'Label sumbu-X grafik harus merender tepat 7 tanggal.');

            // Cocokkan tanggal (atribut & label sumbu-X) dan angka total pada setiap kolom grafik dengan data DB
            foreach ($expected['activity_chart']['days'] as $index => $day) {
                $this->assertSame($day['date'], $columns[$index]->getAttribute('data-chart-date'));
                $this->assertSame((string) $day['total'], trim($columns[$index]->getText()));
                $this->assertSame($day['short_date'], trim($dateLabels[$index]->getText()));
            }

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-05: Bagian Laporan Terbaru, Inspeksi Terbaru, dan Pencapaian SAP menampilkan data mutakhir dari database.
     */
    public function test_tc_05_latest_hazards_inspections_and_sap_match_database(): void
    {
        $expected = $this->fetchExpectedFromDb(self::EMPLOYEE_USER);
        $latestHazard = $expected['latest_hazards']->first();
        $latestInspection = $expected['latest_inspections']->first();

        $this->assertNotNull($latestHazard, 'Data laporan bahaya terbaru harus ada di database.');
        $this->assertNotNull($latestInspection, 'Data inspeksi harian terbaru harus ada di database.');

        $this->browse(function (Browser $browser) use ($expected, $latestHazard, $latestInspection) {
            $this->loginAs($browser, self::EMPLOYEE_USER);

            $browser->assertSee('Laporan Bahaya Terbaru')
                ->assertSee($latestHazard->title)
                ->assertSee('Inspeksi Harian Terbaru')
                ->assertSee($latestInspection->workArea->name)
                ->assertSee('Pencapaian SAP Pribadi')
                ->assertSeeIn('[data-stat-card="sap"] .card-stat-val', (string) $expected['sap']['total_points']);

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-06: Isolasi data — Karyawan B memiliki laporan di database, tetapi Karyawan A tidak melihatnya.
     */
    public function test_tc_06_karyawan_a_isolated_from_karyawan_b_database_records(): void
    {
        // Pastikan data Karyawan B benar-benar tersimpan di database
        $this->assertDatabaseHas('hazard_reports', [
            'client_request_id' => 'dusk-dash-secret-b',
            'title' => self::SECRET_B_TITLE,
        ]);

        $expectedA = $this->fetchExpectedFromDb(self::EMPLOYEE_USER);

        $this->browse(function (Browser $browser) use ($expectedA) {
            $this->loginAs($browser, self::EMPLOYEE_USER);

            $browser->assertPathIs('/dashboard')
                ->assertSeeIn('[data-stat-card="hazards"] .card-stat-val', (string) $expectedA['summary']['hazards'])
                ->assertDontSee(self::SECRET_B_TITLE);

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-07: Pengguna tanpa aktivitas bulan ini di database melihat angka 0 dan empty state.
     */
    public function test_tc_07_empty_user_in_database_shows_zero_and_empty_state(): void
    {
        $expectedEmpty = $this->fetchExpectedFromDb(self::EMPTY_USER);
        $this->assertSame(0, $expectedEmpty['summary']['hazards']);
        $this->assertSame(0, $expectedEmpty['summary']['inspections']);
        $this->assertSame(0, $expectedEmpty['summary']['safety_talks']);
        $this->assertSame(0, $expectedEmpty['sap']['total_points']);

        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::EMPTY_USER);

            $browser->assertPathIs('/dashboard')
                ->assertSeeIn('[data-stat-card="hazards"] .card-stat-val', '0')
                ->assertSeeIn('[data-stat-card="inspections"] .card-stat-val', '0')
                ->assertSeeIn('[data-stat-card="safety-talks"] .card-stat-val', '0')
                ->assertSeeIn('[data-stat-card="sap"] .card-stat-val', '0')
                ->assertSee('Belum ada laporan bahaya')
                ->assertSee('Belum ada inspeksi harian');

            $this->scrollThroughDashboard($browser);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-08: Akses GET /dashboard tanpa sesi login (Guest) diarahkan ke /login.
     */
    public function test_tc_08_guest_redirected_to_login(): void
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
