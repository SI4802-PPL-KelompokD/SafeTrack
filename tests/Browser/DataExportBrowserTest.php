<?php

namespace Tests\Browser;

use App\Models\HazardReport;
use App\Models\User;
use App\Services\DataExportService;
use Database\Seeders\DashboardDummySeeder;
use Database\Seeders\DemoSeeder;
use Facebook\WebDriver\WebDriverBy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * Pengujian Otomatis Browser Chrome (Laravel Dusk) untuk PBI-28: Export Data ke Excel (.xlsx).
 *
 * Seluruh test case terhubung langsung ke database MySQL dan memverifikasi:
 * - Tampilan 5 jenis data & pratinjau jumlah baris aktual dari database
 * - Unduhan file .xlsx untuk kelima jenis data (diverifikasi langsung melalui catatan audit_logs di DB)
 * - Alur alternatif data kosong (4'), validasi rentang tanggal terbalik, serta kontrol akses Admin.
 */
class DataExportBrowserTest extends DuskTestCase
{
    protected const DEMO_PASS = 'DemoOnly!2026';
    protected const ADMIN_USER = 'admin';
    protected const EMPLOYEE_USER = 'karyawan';

    /**
     * Konfigurasi jeda Slow-Motion (~15 detik / 15.000 ms per Test Case).
     */
    protected const TARGET_TC_DURATION_MS = 15000;
    protected const SLOW_MO_CHAR_MS = 45;
    protected const SLOW_MO_FIELD_MS = 500;
    protected const SLOW_MO_SUBMIT_MS = 800;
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
            ->pause(self::SLOW_MO_FIELD_MS);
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
     * Helper: Memilih jenis data, menerapkan pratinjau, mencocokkan jumlah baris DB,
     * menekan tombol Export ke Excel (.xlsx), dan memverifikasi audit_logs di DB.
     */
    protected function runExportScenarioForType(Browser $browser, string $typeKey): void
    {
        $expectedCount = app(DataExportService::class)->countMatchingRows($typeKey, []);
        $this->assertGreaterThan(0, $expectedCount, "Database harus memiliki minimal 1 baris untuk {$typeKey}.");

        $beforeAuditCount = DB::table('audit_logs')->where('action', 'export_excel')->count();

        $browser->visit('/admin/exports')
            ->waitFor("#data_type", 10)
            ->pause(self::SLOW_MO_FIELD_MS)
            ->click("[data-type-card=\"{$typeKey}\"]")
            ->pause(self::SLOW_MO_FIELD_MS)
            ->click('#btnPreviewFilter')
            ->waitFor('[data-matching-count]', 10)
            ->assertSeeIn('[data-matching-count]', (string) $expectedCount)
            ->pause(self::SLOW_MO_SUBMIT_MS)
            ->click('#btnExportXlsx')
            ->pause(1500);

        $afterAuditCount = DB::table('audit_logs')->where('action', 'export_excel')->count();
        $this->assertSame(
            $beforeAuditCount + 1,
            $afterAuditCount,
            "Audit log ekspor .xlsx untuk {$typeKey} harus bertambah 1 baris di database."
        );

        $latestAudit = DB::table('audit_logs')
            ->where('action', 'export_excel')
            ->orderByDesc('id')
            ->first();
        $payload = json_decode((string) $latestAudit->after_values, true);

        $this->assertSame($typeKey, $payload['data_type'] ?? null);
        $this->assertSame($expectedCount, (int) ($payload['row_count'] ?? -1));
        $this->assertStringEndsWith('.xlsx', (string) ($payload['filename'] ?? ''));
    }

    /**
     * TC-01: Admin membuka halaman Ekspor Laporan dan melihat 5 jenis data + filter lengkap.
     */
    public function test_case_01_admin_can_view_export_page(): void
    {
        $expectedHazardCount = app(DataExportService::class)->countMatchingRows(
            DataExportService::TYPE_HAZARD_REPORTS,
            []
        );

        $this->browse(function (Browser $browser) use ($expectedHazardCount) {
            $this->loginAs($browser, self::ADMIN_USER);

            $browser->visit('/admin/exports')
                ->waitFor('#exportForm', 10)
                ->assertSee('Export Data Keselamatan Kerja ke Excel')
                ->assertPresent('[data-type-card="hazard_reports"]')
                ->assertPresent('[data-type-card="daily_inspections"]')
                ->assertPresent('[data-type-card="safety_talks"]')
                ->assertPresent('[data-type-card="employees"]')
                ->assertPresent('[data-type-card="sap_summaries"]')
                ->assertPresent('#start_date')
                ->assertPresent('#end_date')
                ->assertPresent('#department_id')
                ->assertPresent('#status')
                ->assertSeeIn('[data-matching-count]', (string) $expectedHazardCount);

            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-02: Ekspor data Hazard Report ke .xlsx terhubung database.
     */
    public function test_case_02_export_hazard_reports_xlsx(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);
            $this->runExportScenarioForType($browser, DataExportService::TYPE_HAZARD_REPORTS);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-03: Ekspor data Daily Inspection ke .xlsx terhubung database.
     */
    public function test_case_03_export_daily_inspections_xlsx(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);
            $this->runExportScenarioForType($browser, DataExportService::TYPE_DAILY_INSPECTIONS);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-04: Ekspor data Safety Talk ke .xlsx terhubung database.
     */
    public function test_case_04_export_safety_talks_xlsx(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);
            $this->runExportScenarioForType($browser, DataExportService::TYPE_SAFETY_TALKS);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-05: Ekspor Data Karyawan ke .xlsx terhubung database.
     */
    public function test_case_05_export_employees_xlsx(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);
            $this->runExportScenarioForType($browser, DataExportService::TYPE_EMPLOYEES);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-06: Ekspor Data SAP ke .xlsx terhubung database.
     */
    public function test_case_06_export_sap_summaries_xlsx(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);
            $this->runExportScenarioForType($browser, DataExportService::TYPE_SAP_SUMMARIES);
            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-07 (Alur Alternatif 4'): Filter tidak menghasilkan data -> pemberitahuan tampil & file tidak dibuat.
     */
    public function test_case_07_empty_filter_result_shows_notice_without_file(): void
    {
        $beforeAuditCount = DB::table('audit_logs')->where('action', 'export_excel')->count();

        $this->browse(function (Browser $browser) use ($beforeAuditCount) {
            $this->loginAs($browser, self::ADMIN_USER);

            $browser->visit('/admin/exports?data_type=hazard_reports&start_date=2099-01-01&end_date=2099-01-31')
                ->waitFor('[data-matching-count]', 10)
                ->assertSeeIn('[data-matching-count]', '0')
                ->pause(self::SLOW_MO_SUBMIT_MS)
                ->click('#btnExportXlsx')
                ->waitFor('[data-export-empty]', 10)
                ->assertSee('Tidak Ada Data Sesuai Filter');

            $afterAuditCount = DB::table('audit_logs')->where('action', 'export_excel')->count();
            $this->assertSame($beforeAuditCount, $afterAuditCount, 'File tidak boleh dibuat saat data kosong.');

            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-08: Rentang tanggal akhir sebelum tanggal mulai ditolak dengan pesan validasi.
     */
    public function test_case_08_invalid_date_range_rejected(): void
    {
        $this->browse(function (Browser $browser) {
            $this->loginAs($browser, self::ADMIN_USER);

            $browser->visit('/admin/exports?data_type=hazard_reports&start_date=2026-12-20&end_date=2026-12-01')
                ->waitFor('[data-export-validation-error]', 10)
                ->assertSee('Tanggal akhir harus sama dengan atau setelah tanggal mulai.')
                ->pause(self::SLOW_MO_SUBMIT_MS)
                ->click('#btnExportXlsx')
                ->waitFor('[data-export-validation-error]', 10)
                ->assertSee('Tanggal akhir harus sama dengan atau setelah tanggal mulai.');

            $this->finishTestCasePace($browser);
        });
    }

    /**
     * TC-10: Guest diarahkan ke /login dan Karyawan non-admin tidak dapat mengakses halaman ekspor.
     */
    public function test_case_10_non_admin_and_guest_cannot_access_export_page(): void
    {
        $this->browse(function (Browser $browser) {
            // 1. Guest diarahkan ke /login
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit('/admin/exports')
                ->waitForLocation('/login', 10)
                ->assertPathIs('/login');

            // 2. Karyawan non-admin diblokir (403 Forbidden)
            $this->loginAs($browser, self::EMPLOYEE_USER);
            $browser->visit('/admin/exports')
                ->pause(self::SLOW_MO_FIELD_MS)
                ->assertDontSee('Export Data Keselamatan Kerja ke Excel');

            $this->finishTestCasePace($browser);
        });
    }
}
